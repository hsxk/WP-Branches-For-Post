<?php
/**
 * Conservative three-way merge of independently edited top-level blocks.
 *
 * @package WPBranchesForPost
 */

namespace WP_Branches_For_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * This is deliberately a conflict-reduction layer, not an HTML diff.
 * Unsupported, ambiguous or reordered content remains a normal conflict.
 */
final class Block_Merge {
	/**
	 * Return merged content only when both sides' edits are unambiguous.
	 *
	 * @param string $base Content at branch creation.
	 * @param string $original Current public original.
	 * @param string $branch Current working branch.
	 *
	 * @return string|null Null signals that the field must remain a conflict.
	 */
	public static function merge( string $base, string $original, string $branch ): ?string {
		if ( ! function_exists( 'parse_blocks' ) || ! function_exists( 'serialize_blocks' ) ) {
			return null;
		}

		$base_blocks     = self::blocks( $base );
		$original_blocks = self::blocks( $original );
		$branch_blocks   = self::blocks( $branch );
		if ( null === $base_blocks || null === $original_blocks || null === $branch_blocks ) {
			return null;
		}

		$base_keys      = array_map( array( __CLASS__, 'block_hash' ), $base_blocks );
		$original_keys  = array_map( array( __CLASS__, 'block_hash' ), $original_blocks );
		$branch_keys    = array_map( array( __CLASS__, 'block_hash' ), $branch_blocks );
		$base_names     = array_column( $base_blocks, 'identity' );
		$original_names = array_column( $original_blocks, 'identity' );
		$branch_names   = array_column( $branch_blocks, 'identity' );

		// Identical blocks cannot be reliably mapped to their original positions.
		foreach ( array( $base_names, $original_names, $branch_names ) as $keys ) {
			if ( count( $keys ) !== count( array_unique( $keys ) ) ) {
				return null;
			}
		}
		// Moved existing blocks make positional edits ambiguous. Insertions are
		// acceptable; reordering existing blocks is not.
		if ( ! self::preserves_base_order( $base_names, $original_names ) || ! self::preserves_base_order( $base_names, $branch_names ) ) {
			return null;
		}

		$original_edits = self::edits( $base_keys, $original_keys, $original_blocks );
		$branch_edits   = self::edits( $base_keys, $branch_keys, $branch_blocks );
		$edits          = $original_edits;

		foreach ( $branch_edits as $incoming ) {
			$duplicate = false;
			foreach ( $original_edits as $existing ) {
				if ( $existing['start'] === $incoming['start'] && $existing['end'] === $incoming['end'] && $existing['tokens'] === $incoming['tokens'] ) {
					$duplicate = true;
					break;
				}
				if ( self::overlaps( $existing, $incoming ) ) {
					return null;
				}
			}
			if ( ! $duplicate ) {
				$edits[] = $incoming;
			}
		}

		usort(
			$edits,
			static function ( array $left, array $right ): int {
				$start_compare = $left['start'] <=> $right['start'];
				return 0 !== $start_compare ? $start_compare : ( $left['end'] <=> $right['end'] );
			}
		);

		$output = array();
		$cursor = 0;
		foreach ( $edits as $edit ) {
			foreach ( array_slice( $base_blocks, $cursor, $edit['start'] - $cursor ) as $block ) {
				$output[] = $block;
			}
			foreach ( $edit['replacement'] as $block ) {
				$output[] = $block;
			}
			$cursor = $edit['end'];
		}
		foreach ( array_slice( $base_blocks, $cursor ) as $block ) {
			$output[] = $block;
		}

		$merged = implode( '', array_column( $output, 'raw' ) );
		// Postconditions: the new result must still parse and serialize losslessly.
		return null === self::blocks( $merged ) ? null : $merged;
	}

	/**
	 * Represent Gutenberg blocks as lossless spans. WordPress parses whitespace
	 * between blocks as null-name pseudo-blocks; attach those spans to a
	 * neighboring block instead of treating ordinary newlines as conflicts.
	 * Non-whitespace freeform markup still fails closed.
	 *
	 * @param string $content Saved Gutenberg markup.
	 *
	 * @return array<int,array{identity:string,raw:string}>|null
	 */
	private static function blocks( string $content ): ?array {
		if ( strlen( $content ) > 400000 ) {
			return null;
		}
		$parsed = parse_blocks( $content );
		if ( ! is_array( $parsed ) || count( $parsed ) > 256 || serialize_blocks( $parsed ) !== $content ) {
			return null;
		}

		$segments = array();
		$prefix   = '';
		foreach ( $parsed as $block ) {
			if ( ! is_array( $block ) ) {
				return null;
			}
			$raw = serialize_block( $block );
			if ( empty( $block['blockName'] ) ) {
				if ( 1 !== preg_match( '/^\\s*$/u', $raw ) ) {
					return null;
				}
				if ( $segments ) {
					$index = count( $segments ) - 1;

					$segments[ $index ]['raw'] .= $raw;
				} else {
					$prefix .= $raw;
				}
				continue;
			}
			if ( self::has_shared_reference( $block ) ) {
				return null;
			}
			$segments[] = array(
				'identity' => hash( 'sha256', $raw ),
				'raw'      => $prefix . $raw,
			);

			$prefix = '';
		}
		if ( count( $segments ) < 2 || count( $segments ) > 128 ) {
			return null;
		}
		if ( implode( '', array_column( $segments, 'raw' ) ) !== $content ) {
			return null;
		}
		return $segments;
	}

	/**
	 * Determine whether a block, or any block nested inside it, points at shared content.
	 *
	 * Synced patterns and template parts are edited globally, so a document that
	 * references one is never merged automatically.
	 *
	 * @param array $block Parsed Gutenberg block.
	 * @return bool
	 */
	private static function has_shared_reference( array $block ): bool {
		if ( in_array( $block['blockName'] ?? '', array( 'core/block', 'core/template-part' ), true ) ) {
			return true;
		}
		foreach ( $block['innerBlocks'] ?? array() as $inner ) {
			if ( self::has_shared_reference( $inner ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Determine whether the surviving baseline blocks are still in their original order.
	 *
	 * New blocks that do not exist in the baseline are ignored.
	 *
	 * @param array $base Baseline block identities, in order.
	 * @param array $side Block identities of the original or branch version.
	 * @return bool False when any baseline block was moved.
	 */
	private static function preserves_base_order( array $base, array $side ): bool {
		$positions = array_flip( $base );
		$previous  = -1;
		foreach ( $side as $token ) {
			if ( ! array_key_exists( $token, $positions ) ) {
				continue;
			}
			if ( $positions[ $token ] <= $previous ) {
				return false;
			}
			$previous = $positions[ $token ];
		}
		return true;
	}

	/**
	 * Build the comparison token for one top-level block, including attached whitespace.
	 *
	 * @param array $block Top-level span with a "raw" markup string.
	 * @return string SHA-256 hash of the markup.
	 */
	private static function block_hash( array $block ): string {
		return hash( 'sha256', $block['raw'] );
	}

	/**
	 * Find minimal changed ranges using longest common subsequence anchors.
	 *
	 * @param array $base Base block identities.
	 * @param array $side Side block identities.
	 * @param array $blocks Parsed side spans.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function edits( array $base, array $side, array $blocks ): array {
		// $dp[i][j] is the longest common subsequence length of base[i..] and side[j..].
		$n  = count( $base );
		$m  = count( $side );
		$dp = array_fill( 0, $n + 1, array_fill( 0, $m + 1, 0 ) );
		for ( $i = $n - 1; $i >= 0; --$i ) {
			for ( $j = $m - 1; $j >= 0; --$j ) {
				$dp[ $i ][ $j ] = $base[ $i ] === $side[ $j ]
					? 1 + $dp[ $i + 1 ][ $j + 1 ]
					: max( $dp[ $i + 1 ][ $j ], $dp[ $i ][ $j + 1 ] );
			}
		}

		$anchors = array();
		$i       = 0;
		$j       = 0;
		while ( $i < $n && $j < $m ) {
			if ( $base[ $i ] === $side[ $j ] ) {
				$anchors[] = array( $i, $j );
				++$i;
				++$j;
			} elseif ( $dp[ $i + 1 ][ $j ] >= $dp[ $i ][ $j + 1 ] ) {
				++$i;
			} else {
				++$j;
			}
		}
		$anchors[] = array( $n, $m );

		// Everything between two anchors (unchanged blocks) is one edit.
		$edits    = array();
		$base_pos = 0;
		$side_pos = 0;
		foreach ( $anchors as $anchor ) {
			if ( $anchor[0] > $base_pos || $anchor[1] > $side_pos ) {
				$edits[] = array(
					'start'       => $base_pos,
					'end'         => $anchor[0],
					'tokens'      => array_slice( $side, $side_pos, $anchor[1] - $side_pos ),
					'replacement' => array_slice( $blocks, $side_pos, $anchor[1] - $side_pos ),
				);
			}
			$base_pos = $anchor[0] + 1;
			$side_pos = $anchor[1] + 1;
		}

		return $edits;
	}

	/**
	 * Determine whether two edit ranges touch the same baseline blocks.
	 *
	 * An edit with equal start and end is a pure insertion. Insertions at the same
	 * position, or on the boundary of another edit, count as overlapping because
	 * their relative order would be a guess.
	 *
	 * @param array $a Edit from the original, with "start" and "end" offsets.
	 * @param array $b Edit from the branch, with "start" and "end" offsets.
	 * @return bool
	 */
	private static function overlaps( array $a, array $b ): bool {
		if ( $a['start'] === $a['end'] ) {
			return $a['start'] >= $b['start'] && $a['start'] <= $b['end'];
		}
		if ( $b['start'] === $b['end'] ) {
			return $b['start'] >= $a['start'] && $b['start'] <= $a['end'];
		}
		return max( $a['start'], $b['start'] ) < min( $a['end'], $b['end'] );
	}
}
