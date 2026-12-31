<?php
/**
 * Real WordPress 7.1 integration checks for the 2.1 branch workflow.
 *
 * Run with:
 * wp eval-file wp-content/plugins/wp-branches-for-post/tests/wp-real-2.1.php
 */

use WP_Branches_For_Post\Admin;
use WP_Branches_For_Post\Branch_Service;
use WP_Branches_For_Post\Merge_Service;
use WP_Branches_For_Post\REST_Controller;
use WP_Branches_For_Post\Sync_Service;

$GLOBALS['wbfp_checks'] = 0;
$created_posts          = array();
$created_users          = array();
$created_terms          = array();
$created_taxonomies     = array();

function wbfp_check( $condition, string $message ): void {
	++$GLOBALS['wbfp_checks'];
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
	echo "PASS {$GLOBALS['wbfp_checks']}: {$message}\n";
}

function wbfp_track_post( int $id ): int {
	global $created_posts;
	$created_posts[] = $id;
	return $id;
}

function wbfp_make_post( array $overrides = array() ): int {
	$data = array_merge(
		array(
			'post_title'   => 'Original title',
			'post_content' => 'Original content',
			'post_excerpt' => 'Original excerpt',
			'post_status'  => 'publish',
			'post_type'    => 'post',
			'post_author'  => get_current_user_id(),
		),
		$overrides
	);
	$id   = wp_insert_post( $data, true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	return wbfp_track_post( (int) $id );
}

function wbfp_snapshot_hash( int $post_id ): string {
	$snapshot = Sync_Service::snapshot( $post_id );
	return $snapshot ? Sync_Service::snapshot_hash_from_payload( $snapshot ) : '';
}

$admin_id = get_current_user_id();
if ( ! $admin_id ) {
	$admin_id = username_exists( 'wbfp-test-admin' );
	if ( ! $admin_id ) {
		$admin_id        = wp_create_user( 'wbfp-test-admin', 'wbfp-test-password', 'wbfp-test@example.test' );
		$created_users[] = $admin_id;
	}
	$user = new WP_User( $admin_id );
	$user->set_role( 'administrator' );
}
wp_set_current_user( $admin_id );

$branches = new Branch_Service();
$merges   = new Merge_Service( $branches );
$rest     = new REST_Controller( $branches, $merges );

try {
	// 1-5: creation + baseline + branch visibility.
	$original_id = wbfp_make_post(
		array(
			'post_name' => 'wbfp-original',
		)
	);
	update_post_meta( $original_id, 'wbfp_test_meta', 'base-meta' );
	wp_set_object_terms( $original_id, array( 'Uncategorized' ), 'category', false );

	$branch_id = $branches->create( $original_id );
	wbfp_check( ! is_wp_error( $branch_id ), 'Create a branch through the real service layer' );
	$branch_id       = (int) $branch_id;
	$created_posts[] = $branch_id;
	wbfp_check( 'draft' === get_post_status( $branch_id ), 'New branch is draft' );
	wbfp_check( $original_id === $branches->get_original_id( $branch_id ), 'Branch relationship points to original' );
	wbfp_check( is_array( get_post_meta( $branch_id, Branch_Service::META_BASE_SNAPSHOT, true ) ), '2.1 stores a full base snapshot' );
	wbfp_check( Branch_Service::CONFLICT_CLEAN === $branches->conflict_state( $branch_id ), 'Fresh branch starts clean' );

	wp_update_post(
		array(
			'ID'          => $branch_id,
			'post_status' => 'publish',
		)
	);
	wbfp_check( 'draft' === get_post_status( $branch_id ), 'Normal WordPress publish attempt is forced back to draft' );

	// 6-10: non-overlapping original + branch changes and selective merge.
	wp_update_post(
		array(
			'ID'           => $branch_id,
			'post_content' => 'Branch content v2',
		)
	);
	wp_update_post(
		array(
			'ID'           => $original_id,
			'post_excerpt' => 'Original excerpt v2',
		)
	);
	$analysis = $branches->analyze_branch( $branch_id );
	wbfp_check( Branch_Service::CONFLICT_REBASE === $analysis['state'], 'Non-overlapping original changes are rebase-available, not conflicts' );
	wbfp_check( empty( $analysis['analysis']['conflicts'] ), 'Non-overlapping edits produce zero conflicts' );

	$result = $merges->merge( $branch_id, false );
	wbfp_check( $original_id === $result, 'Normal three-way merge succeeds without forcing' );
	$original = get_post( $original_id );
	wbfp_check( 'Branch content v2' === $original->post_content, 'Branch-only content change is applied' );
	wbfp_check( 'Original excerpt v2' === $original->post_excerpt, 'Original-only excerpt change is preserved' );
	wbfp_check( 'trash' === get_post_status( $branch_id ), 'Merged branch moves to Trash' );

	// 11-15: automatic rebase preserves both sides.
	$rebase_original = wbfp_make_post();
	$rebase_branch   = $branches->create( $rebase_original );
	wbfp_check( ! is_wp_error( $rebase_branch ), 'Create branch for rebase scenario' );
	$rebase_branch   = (int) $rebase_branch;
	$created_posts[] = $rebase_branch;
	wp_update_post(
		array(
			'ID'           => $rebase_branch,
			'post_content' => 'Branch rebase content',
		)
	);
	wp_update_post(
		array(
			'ID'           => $rebase_original,
			'post_excerpt' => 'Original rebase excerpt',
		)
	);
	wbfp_check( Branch_Service::CONFLICT_REBASE === $branches->conflict_state( $rebase_branch ), 'Rebase scenario detected' );
	$rebased = $branches->rebase( $rebase_branch );
	wbfp_check( $rebase_branch === $rebased, 'Update branch from original succeeds' );
	$rebased_post = get_post( $rebase_branch );
	wbfp_check( 'Branch rebase content' === $rebased_post->post_content, 'Rebase preserves branch content' );
	wbfp_check( 'Original rebase excerpt' === $rebased_post->post_excerpt, 'Rebase imports original-only excerpt' );
	wbfp_check( Branch_Service::CONFLICT_CLEAN === $branches->conflict_state( $rebase_branch ), 'Rebased branch gets a fresh clean baseline' );

	// 16-21: true conflict and force merge semantics.
	$conflict_original = wbfp_make_post();
	$conflict_branch   = $branches->create( $conflict_original );
	wbfp_check( ! is_wp_error( $conflict_branch ), 'Create branch for conflict scenario' );
	$conflict_branch = (int) $conflict_branch;
	$created_posts[] = $conflict_branch;
	wp_update_post(
		array(
			'ID'         => $conflict_original,
			'post_title' => 'Original competing title',
		)
	);
	wp_update_post(
		array(
			'ID'         => $conflict_branch,
			'post_title' => 'Branch competing title',
		)
	);
	$conflict_analysis = $branches->analyze_branch( $conflict_branch );
	wbfp_check( Branch_Service::CONFLICT_CONFLICT === $conflict_analysis['state'], 'Same-field divergent edits become a real conflict' );
	wbfp_check( in_array( 'post.post_title', $conflict_analysis['analysis']['conflicts'], true ), 'Conflict identifies the exact title path' );
	$blocked = $merges->merge( $conflict_branch, false );
	wbfp_check( is_wp_error( $blocked ) && 'wbfp_merge_conflict' === $blocked->get_error_code(), 'Normal merge is blocked on true conflict' );

	$deny_force = static function () {
		return false;
	};
	add_filter( 'wbfp_can_force_merge', $deny_force, 10, 4 );
	$denied = $merges->merge( $conflict_branch, true );
	wbfp_check( is_wp_error( $denied ) && 'wbfp_cannot_force_merge' === $denied->get_error_code(), 'Force merge permission filter is enforced' );
	remove_filter( 'wbfp_can_force_merge', $deny_force, 10 );

	$forced = $merges->merge( $conflict_branch, true );
	wbfp_check( $conflict_original === $forced, 'Authorized force merge succeeds' );
	wbfp_check( 'Branch competing title' === get_post( $conflict_original )->post_title, 'Force merge prefers branch value on the reviewed conflict' );

	// 22-26: hierarchical URL identity preservation.
	$parent_a        = wbfp_make_post(
		array(
			'post_type'  => 'page',
			'post_title' => 'Parent A',
			'post_name'  => 'parent-a',
		)
	);
	$parent_b        = wbfp_make_post(
		array(
			'post_type'  => 'page',
			'post_title' => 'Parent B',
			'post_name'  => 'parent-b',
		)
	);
	$page_id         = wbfp_make_post(
		array(
			'post_type'   => 'page',
			'post_title'  => 'Child page',
			'post_name'   => 'child-page',
			'post_parent' => $parent_a,
		)
	);
	$page_uri_before = get_page_uri( $page_id );
	$page_branch     = $branches->create( $page_id );
	wbfp_check( ! is_wp_error( $page_branch ), 'Create hierarchical page branch' );
	$page_branch     = (int) $page_branch;
	$created_posts[] = $page_branch;
	wp_update_post(
		array(
			'ID'           => $page_branch,
			'post_parent'  => $parent_b,
			'post_content' => 'Changed child content',
		)
	);
	$page_merge = $merges->merge( $page_branch, false );
	wbfp_check( $page_id === $page_merge, 'Page branch merges successfully' );
	wbfp_check( $parent_a === (int) get_post( $page_id )->post_parent, 'Merge never applies branch post_parent' );
	wbfp_check( $page_uri_before === get_page_uri( $page_id ), 'Hierarchical page URI is preserved' );
	wbfp_check( 'Changed child content' === get_post( $page_id )->post_content, 'Page content still merges while parent stays fixed' );

	// 27-31: identity-only original changes are informational and preserved.
	$identity_original = wbfp_make_post( array( 'post_name' => 'identity-base' ) );
	$identity_branch   = $branches->create( $identity_original );
	wbfp_check( ! is_wp_error( $identity_branch ), 'Create branch for identity-only changes' );
	$identity_branch = (int) $identity_branch;
	$created_posts[] = $identity_branch;
	wp_update_post(
		array(
			'ID'        => $identity_original,
			'post_name' => 'identity-new',
		)
	);
	$identity_analysis = $branches->analyze_branch( $identity_branch );
	wbfp_check( Branch_Service::CONFLICT_INFORMATIONAL === $identity_analysis['state'], 'Slug-only original edit is informational, not a content conflict' );
	wp_update_post(
		array(
			'ID'           => $identity_branch,
			'post_content' => 'Identity-safe branch content',
		)
	);
	$identity_merge = $merges->merge( $identity_branch, false );
	wbfp_check( $identity_original === $identity_merge, 'Informational identity changes do not block normal merge' );
	wbfp_check( 'identity-new' === get_post( $identity_original )->post_name, 'Original slug is preserved' );
	wbfp_check( 'Identity-safe branch content' === get_post( $identity_original )->post_content, 'Branch content applies alongside preserved identity' );

	// 32-36: rollback after an injected meta write failure.
	$rollback_original = wbfp_make_post();
	update_post_meta( $rollback_original, 'wbfp_test_meta', 'base-value' );
	$rollback_branch = $branches->create( $rollback_original );
	wbfp_check( ! is_wp_error( $rollback_branch ), 'Create branch for merge rollback test' );
	$rollback_branch = (int) $rollback_branch;
	$created_posts[] = $rollback_branch;
	update_post_meta( $rollback_branch, 'wbfp_test_meta', 'branch-value' );
	wp_update_post(
		array(
			'ID'           => $rollback_branch,
			'post_content' => 'Branch content that must roll back',
		)
	);
	$before_hash = wbfp_snapshot_hash( $rollback_original );
	$failed_once = false;
	$fail_add    = static function ( $check, $object_id, $meta_key ) use ( $rollback_original, &$failed_once ) {
		if ( ! $failed_once && (int) $object_id === $rollback_original && 'wbfp_test_meta' === $meta_key ) {
			$failed_once = true;
			return false;
		}
		return $check;
	};
	add_filter( 'add_post_metadata', $fail_add, 10, 3 );
	$rollback_result = $merges->merge( $rollback_branch, false );
	remove_filter( 'add_post_metadata', $fail_add, 10 );
	wbfp_check( is_wp_error( $rollback_result ) && 'wbfp_merge_rolled_back' === $rollback_result->get_error_code(), 'Injected merge failure reports a successful rollback' );
	wbfp_check( $before_hash === wbfp_snapshot_hash( $rollback_original ), 'Original mergeable state exactly matches pre-merge snapshot after rollback' );
	wbfp_check( 'draft' === get_post_status( $rollback_branch ), 'Failed merge keeps branch active instead of trashing it' );

	// 37-40: rollback after an injected rebase write failure.
	$rebase_rollback_original = wbfp_make_post();
	update_post_meta( $rebase_rollback_original, 'wbfp_test_meta', 'base-rebase' );
	$rebase_rollback_branch = $branches->create( $rebase_rollback_original );
	wbfp_check( ! is_wp_error( $rebase_rollback_branch ), 'Create branch for rebase rollback test' );
	$rebase_rollback_branch = (int) $rebase_rollback_branch;
	$created_posts[]        = $rebase_rollback_branch;
	wp_update_post(
		array(
			'ID'           => $rebase_rollback_original,
			'post_excerpt' => 'Original changed before failing rebase',
		)
	);
	update_post_meta( $rebase_rollback_branch, 'wbfp_test_meta', 'branch-rebase' );
	$branch_before_hash = wbfp_snapshot_hash( $rebase_rollback_branch );
	$failed_rebase_once = false;
	$fail_rebase_add    = static function ( $check, $object_id, $meta_key ) use ( $rebase_rollback_branch, &$failed_rebase_once ) {
		if ( ! $failed_rebase_once && (int) $object_id === $rebase_rollback_branch && 'wbfp_test_meta' === $meta_key ) {
			$failed_rebase_once = true;
			return false;
		}
		return $check;
	};
	add_filter( 'add_post_metadata', $fail_rebase_add, 10, 3 );
	$rebase_rollback_result = $branches->rebase( $rebase_rollback_branch );
	remove_filter( 'add_post_metadata', $fail_rebase_add, 10 );
	wbfp_check( is_wp_error( $rebase_rollback_result ) && 'wbfp_rebase_rolled_back' === $rebase_rollback_result->get_error_code(), 'Injected rebase failure reports rollback' );
	wbfp_check( $branch_before_hash === wbfp_snapshot_hash( $rebase_rollback_branch ), 'Branch mergeable state is restored after failed rebase' );



	// Rebase freshness: original changes after analysis must be detected before branch writes.
	$rebase_race_original = wbfp_make_post();
	$rebase_race_branch   = $branches->create( $rebase_race_original );
	wbfp_check( ! is_wp_error( $rebase_race_branch ), 'Create branch for rebase freshness race test' );
	$rebase_race_branch = (int) $rebase_race_branch;
	$created_posts[]    = $rebase_race_branch;
	wp_update_post(
		array(
			'ID'           => $rebase_race_branch,
			'post_content' => 'Branch content before rebase race',
		)
	);
	wp_update_post(
		array(
			'ID'           => $rebase_race_original,
			'post_excerpt' => 'Original change that makes rebase available',
		)
	);
	$rebase_race_before = wbfp_snapshot_hash( $rebase_race_branch );
	$rebase_field_calls = 0;
	$inject_rebase_race = static function ( $fields ) use ( &$rebase_field_calls, $rebase_race_original ) {
		++$rebase_field_calls;
		if ( 3 === $rebase_field_calls ) {
			wp_update_post(
				array(
					'ID'         => $rebase_race_original,
					'post_title' => 'Concurrent original change during rebase',
				)
			);
		}
		return $fields;
	};
	add_filter( 'wbfp_mergeable_post_fields', $inject_rebase_race, 999 );
	$rebase_race_result = $branches->rebase( $rebase_race_branch );
	remove_filter( 'wbfp_mergeable_post_fields', $inject_rebase_race, 999 );
	wbfp_check( is_wp_error( $rebase_race_result ) && 'wbfp_rebase_state_changed' === $rebase_race_result->get_error_code(), 'Rebase rejects original changes that arrive after analysis' );
	wbfp_check( $rebase_race_before === wbfp_snapshot_hash( $rebase_race_branch ), 'Stale rebase rejection leaves branch state unchanged' );
	wbfp_check( 'Concurrent original change during rebase' === get_post( $rebase_race_original )->post_title, 'Concurrent original change remains untouched after rebase rejection' );
	wbfp_check( Branch_Service::CONFLICT_REBASE === $branches->conflict_state( $rebase_race_branch ), 'Rejected rebase remains available for a fresh review' );

	// Baseline metadata failure after a successful rebase write must roll everything back.
	$baseline_original = wbfp_make_post();
	$baseline_branch   = $branches->create( $baseline_original );
	wbfp_check( ! is_wp_error( $baseline_branch ), 'Create branch for baseline metadata rollback test' );
	$baseline_branch = (int) $baseline_branch;
	$created_posts[] = $baseline_branch;
	wp_update_post(
		array(
			'ID'           => $baseline_branch,
			'post_content' => 'Branch content before baseline failure',
		)
	);
	wp_update_post(
		array(
			'ID'           => $baseline_original,
			'post_excerpt' => 'Original excerpt before baseline failure',
		)
	);
	$baseline_branch_before   = wbfp_snapshot_hash( $baseline_branch );
	$baseline_snapshot_before = $branches->get_base_snapshot( $baseline_branch );
	$baseline_hash_before     = (string) get_post_meta( $baseline_branch, Branch_Service::META_BASE_HASH, true );
	$blocked_baseline_write   = false;
	$fail_baseline_update     = static function ( $check, $object_id, $meta_key ) use ( $baseline_branch, &$blocked_baseline_write ) {
		if ( ! $blocked_baseline_write && $baseline_branch === (int) $object_id && Branch_Service::META_BASE_SNAPSHOT === $meta_key ) {
			$blocked_baseline_write = true;
			return false;
		}
		return $check;
	};
	add_filter( 'update_post_metadata', $fail_baseline_update, 10, 3 );
	$baseline_rebase_result = $branches->rebase( $baseline_branch );
	remove_filter( 'update_post_metadata', $fail_baseline_update, 10 );
	wbfp_check( is_wp_error( $baseline_rebase_result ) && 'wbfp_rebase_baseline_rolled_back' === $baseline_rebase_result->get_error_code(), 'Failed baseline metadata write reports a fully rolled-back rebase' );
	wbfp_check( $baseline_branch_before === wbfp_snapshot_hash( $baseline_branch ), 'Branch content/meta/taxonomy state is restored after baseline write failure' );
	wbfp_check( $baseline_hash_before === (string) get_post_meta( $baseline_branch, Branch_Service::META_BASE_HASH, true ), 'Previous baseline hash is restored after failed rebase' );
	wbfp_check( Sync_Service::state_hash_from_payload( $baseline_snapshot_before ) === Sync_Service::state_hash_from_payload( $branches->get_base_snapshot( $baseline_branch ) ), 'Previous full baseline snapshot is restored after failed rebase' );
	wbfp_check( Branch_Service::CONFLICT_REBASE === $branches->conflict_state( $baseline_branch ), 'Rolled-back branch still reports the original non-conflicting update as available' );

	// 41-44: synced pattern detection.
	$pattern_id       = wbfp_make_post(
		array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			'post_title'   => 'Shared pattern',
			'post_content' => '<!-- wp:paragraph --><p>Shared</p><!-- /wp:paragraph -->',
		)
	);
	$pattern_original = wbfp_make_post();
	$pattern_branch   = $branches->create( $pattern_original );
	wbfp_check( ! is_wp_error( $pattern_branch ), 'Create branch for synced-pattern warning test' );
	$pattern_branch  = (int) $pattern_branch;
	$created_posts[] = $pattern_branch;
	wp_update_post(
		array(
			'ID'           => $pattern_branch,
			'post_content' => '<!-- wp:block {"ref":' . $pattern_id . '} /-->',
		)
	);
	$refs = Sync_Service::synced_pattern_refs( $pattern_branch );
	wbfp_check( in_array( $pattern_id, $refs, true ), 'Synced pattern reference is detected from real block markup' );

	// 45-49: REST review payload.
	$request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $pattern_branch . '/status' );
	$request->set_param( 'id', $pattern_branch );
	wbfp_check( $rest->can_read_status( $request ), 'Authorized user may read branch status' );
	$response = $rest->status( $request );
	$data     = $response->get_data();
	wbfp_check( 'branch' === $data['type'], 'REST status identifies branch' );
	wbfp_check( 1 === $data['synced_pattern_count'], 'REST status reports synced pattern count' );
	wbfp_check( isset( $data['review']['branch_changes'] ), 'REST status includes three-way review paths' );

	// 50-53: legacy compatibility.
	$legacy_original = wbfp_make_post();
	$legacy_branch   = wbfp_make_post(
		array(
			'post_status'  => 'draft',
			'post_content' => 'Legacy branch content',
		)
	);
	update_post_meta( $legacy_branch, '_original_post_id', $legacy_original );
	update_post_meta( $legacy_branch, Branch_Service::META_BASE_HASH, Sync_Service::legacy_snapshot_hash( $legacy_original ) );
	wbfp_check( Branch_Service::CONFLICT_CLEAN === $branches->conflict_state( $legacy_branch ), '2.0-style branch remains clean when original is unchanged' );
	$legacy_merge = $merges->merge( $legacy_branch, false );
	wbfp_check( $legacy_original === $legacy_merge, 'Clean legacy branch still merges normally' );
	wbfp_check( 'Legacy branch content' === get_post( $legacy_original )->post_content, 'Legacy branch content is copied to original' );

	// 54-57: unauthorized create and discard behavior.
	$contributor_id = username_exists( 'wbfp-test-contributor' );
	if ( ! $contributor_id ) {
		$contributor_id  = wp_create_user( 'wbfp-test-contributor', 'wbfp-test-password', 'wbfp-contributor@example.test' );
		$created_users[] = $contributor_id;
	}
	$contributor = new WP_User( $contributor_id );
	$contributor->set_role( 'contributor' );
	$private_original = wbfp_make_post( array( 'post_author' => $admin_id ) );
	wp_set_current_user( $contributor_id );
	wbfp_check( ! $branches->can_create( $private_original ), 'Contributor cannot branch another author\'s post without edit capability' );
	wp_set_current_user( $admin_id );

	$discard_original = wbfp_make_post();
	$discard_branch   = $branches->create( $discard_original );
	wbfp_check( ! is_wp_error( $discard_branch ), 'Create branch for discard test' );
	$discard_branch  = (int) $discard_branch;
	$created_posts[] = $discard_branch;
	$discarded       = $merges->discard( $discard_branch );
	wbfp_check( true === $discarded, 'Discard succeeds for authorized user' );
	wbfp_check( 'trash' === get_post_status( $discard_branch ), 'Discard moves branch to Trash' );


	// Review-token freshness: a user cannot merge a state different from the one reviewed.
	$token_original = wbfp_make_post();
	$token_branch   = $branches->create( $token_original );
	wbfp_check( ! is_wp_error( $token_branch ), 'Create branch for reviewed-state token test' );
	$token_branch    = (int) $token_branch;
	$created_posts[] = $token_branch;
	wp_update_post(
		array(
			'ID'           => $token_branch,
			'post_content' => 'Reviewed token branch content',
		)
	);

	$token_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $token_branch . '/status' );
	$token_request->set_param( 'id', $token_branch );
	$token_status = $rest->status( $token_request )->get_data();
	wbfp_check( ! empty( $token_status['review_token'] ), 'REST status exposes a non-empty review token' );
	$stale_token = (string) $token_status['review_token'];

	wp_update_post(
		array(
			'ID'           => $token_branch,
			'post_excerpt' => 'Changed after the prior review',
		)
	);
	$fresh_status = $rest->status( $token_request )->get_data();
	wbfp_check( $stale_token !== (string) $fresh_status['review_token'], 'Review token changes when branch state changes' );

	$stale_merge_request = new WP_REST_Request( 'POST', '/wbfp/v1/branches/' . $token_branch . '/merge' );
	$stale_merge_request->set_param( 'id', $token_branch );
	$stale_merge_request->set_param( 'force', false );
	$stale_merge_request->set_param( 'review_token', $stale_token );
	$stale_merge = $rest->merge_branch( $stale_merge_request );
	wbfp_check( is_wp_error( $stale_merge ) && 'wbfp_review_state_changed' === $stale_merge->get_error_code(), 'REST merge rejects a stale reviewed-state token' );
	wbfp_check( 'draft' === get_post_status( $token_branch ), 'Stale-token rejection leaves the branch active' );

	// Stale-write race: change the original after the second analysis but before apply.
	$race_original = wbfp_make_post();
	$race_branch   = $branches->create( $race_original );
	wbfp_check( ! is_wp_error( $race_branch ), 'Create branch for merge race test' );
	$race_branch     = (int) $race_branch;
	$created_posts[] = $race_branch;
	wp_update_post(
		array(
			'ID'           => $race_branch,
			'post_content' => 'Race-test branch content',
		)
	);
	$mergeable_calls = 0;
	$inject_race     = static function ( $fields ) use ( &$mergeable_calls, $race_original ) {
		++$mergeable_calls;
		if ( 4 === $mergeable_calls ) {
			wp_update_post(
				array(
					'ID'           => $race_original,
					'post_excerpt' => 'Concurrent original save during merge',
				)
			);
		}
		return $fields;
	};
	add_filter( 'wbfp_mergeable_post_fields', $inject_race, 999 );
	$race_result = $merges->merge( $race_branch, false );
	remove_filter( 'wbfp_mergeable_post_fields', $inject_race, 999 );
	wbfp_check( is_wp_error( $race_result ) && 'wbfp_review_state_changed' === $race_result->get_error_code(), 'Service layer rejects an original that changes after review analysis' );
	wbfp_check( 'Concurrent original save during merge' === get_post( $race_original )->post_excerpt, 'Concurrent original change is preserved when stale merge is rejected' );
	wbfp_check( 'draft' === get_post_status( $race_branch ), 'Race rejection keeps the branch active for a fresh review' );

	// Branch cleanup failure: original must roll back instead of returning a partial success.
	$cleanup_original = wbfp_make_post();
	$cleanup_branch   = $branches->create( $cleanup_original );
	wbfp_check( ! is_wp_error( $cleanup_branch ), 'Create branch for post-merge cleanup rollback test' );
	$cleanup_branch  = (int) $cleanup_branch;
	$created_posts[] = $cleanup_branch;
	wp_update_post(
		array(
			'ID'           => $cleanup_branch,
			'post_content' => 'Content that must not remain after cleanup failure',
		)
	);
	$cleanup_before = wbfp_snapshot_hash( $cleanup_original );
	$prevent_trash  = static function ( $trash, $post ) use ( $cleanup_branch ) {
		if ( $post instanceof WP_Post && $cleanup_branch === (int) $post->ID ) {
			return false;
		}
		return $trash;
	};
	add_filter( 'pre_trash_post', $prevent_trash, 10, 2 );
	$cleanup_result = $merges->merge( $cleanup_branch, false );
	remove_filter( 'pre_trash_post', $prevent_trash, 10 );
	wbfp_check( is_wp_error( $cleanup_result ) && 'wbfp_merge_cleanup_rolled_back' === $cleanup_result->get_error_code(), 'Trash failure rolls the original back instead of returning success' );
	wbfp_check( $cleanup_before === wbfp_snapshot_hash( $cleanup_original ), 'Original state exactly matches its pre-merge snapshot after cleanup rollback' );
	wbfp_check( 'draft' === get_post_status( $cleanup_branch ), 'Cleanup rollback leaves the branch active' );

	// Classic Editor and list actions follow the same 2.1 state semantics.
	$admin_ui         = new Admin( $branches, $merges );
	$ui_safe_original = wbfp_make_post();
	$ui_safe_branch   = $branches->create( $ui_safe_original );
	wbfp_check( ! is_wp_error( $ui_safe_branch ), 'Create branch for safe Classic Editor action test' );
	$ui_safe_branch  = (int) $ui_safe_branch;
	$created_posts[] = $ui_safe_branch;
	wp_update_post(
		array(
			'ID'           => $ui_safe_original,
			'post_excerpt' => 'Newer non-conflicting original work',
		)
	);
	$safe_actions = $admin_ui->row_actions( array(), get_post( $ui_safe_branch ) );
	wbfp_check( isset( $safe_actions['wbfp_merge'] ) && ! isset( $safe_actions['wbfp_review'] ), 'List row keeps normal merge for rebase-available non-conflicting state' );

	$safe_states = $admin_ui->post_states( array(), get_post( $ui_safe_branch ) );
	wbfp_check(
		isset( $safe_states['wbfp_branch'] )
		&& false !== strpos( $safe_states['wbfp_branch'], '#' . $ui_safe_original )
		&& false !== strpos( $safe_states['wbfp_branch'], get_the_title( $ui_safe_original ) ),
		'Branch list state identifies the original by ID and title'
	);

	$status_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $ui_safe_original . '/status' );
	$status_request->set_param( 'id', $ui_safe_original );
	$original_status = $rest->status( $status_request )->get_data();
	wbfp_check(
		! empty( $original_status['branches'][0]['modified_human'] ),
		'Original status includes a human-readable branch modified time'
	);

	$previous_screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	$previous_wp_query = $GLOBALS['wp_the_query'] ?? null;
	set_current_screen( 'edit-post' );
	$_GET['wbfp_view'] = 'branches';
	$branch_views      = $admin_ui->branch_views( array() );
	wbfp_check( isset( $branch_views['wbfp_branches'] ), 'Posts list exposes a dedicated existing-branches view' );

	$page_filter_original = wbfp_make_post(
		array(
			'post_type'  => 'page',
			'post_title' => 'Branch view page',
		)
	);
	$page_filter_branch   = $branches->create( $page_filter_original );
	wbfp_check( ! is_wp_error( $page_filter_branch ), 'Create page branch for Pages list filter test' );
	$page_filter_branch = (int) $page_filter_branch;
	$created_posts[]    = $page_filter_branch;
	set_current_screen( 'edit-page' );
	$page_branch_views = $admin_ui->branch_views( array() );
	wbfp_check( isset( $page_branch_views['wbfp_branches'] ), 'Pages list exposes a dedicated existing-branches view' );
	set_current_screen( 'edit-post' );

	$branch_query            = new WP_Query();
	$GLOBALS['wp_the_query'] = $branch_query;
	$admin_ui->filter_branch_view_query( $branch_query );
	$branch_meta_query = $branch_query->get( 'meta_query' );
	wbfp_check(
		is_array( $branch_meta_query )
		&& 'OR' === ( $branch_meta_query['relation'] ?? '' )
		&& Branch_Service::META_ORIGINAL_ID === ( $branch_meta_query[0]['key'] ?? '' ),
		'Dedicated branch view filters the main list query by branch relationship'
	);

	$post_branch_query = new WP_Query(
		array(
			'post_type'      => 'post',
			'post_status'    => array( 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => $branch_meta_query,
		)
	);
	$post_branch_ids   = array_map( 'intval', $post_branch_query->posts );
	wbfp_check(
		in_array( $ui_safe_branch, $post_branch_ids, true )
		&& ! in_array( $ui_safe_original, $post_branch_ids, true )
		&& ! in_array( $page_filter_branch, $post_branch_ids, true ),
		'Posts branch query returns branches without leaking originals or Pages'
	);

	$page_branch_query = new WP_Query(
		array(
			'post_type'      => 'page',
			'post_status'    => array( 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => $branch_meta_query,
		)
	);
	$page_branch_ids   = array_map( 'intval', $page_branch_query->posts );
	wbfp_check(
		in_array( $page_filter_branch, $page_branch_ids, true )
		&& ! in_array( $ui_safe_branch, $page_branch_ids, true ),
		'Pages branch query stays isolated from Post branches'
	);

	$author_id = wp_create_user( 'wbfp-branch-author', 'wbfp-test-password', 'wbfp-branch-author@example.test' );
	if ( is_wp_error( $author_id ) ) {
		throw new RuntimeException( $author_id->get_error_message() );
	}
	$author_id       = (int) $author_id;
	$created_users[] = $author_id;
	( new WP_User( $author_id ) )->set_role( 'author' );
	wp_set_current_user( $author_id );

	$author_original = wbfp_make_post(
		array(
			'post_author' => $author_id,
			'post_title'  => 'Author-owned branch source',
		)
	);
	$author_branch   = $branches->create( $author_original );
	wbfp_check( ! is_wp_error( $author_branch ), 'Author can create a branch for an editable own post' );
	$author_branch   = (int) $author_branch;
	$created_posts[] = $author_branch;

	$author_legacy_original = wbfp_make_post(
		array(
			'post_author' => $author_id,
			'post_title'  => 'Author-owned legacy branch source',
		)
	);
	$author_legacy_branch   = wbfp_make_post(
		array(
			'post_author' => $author_id,
			'post_status' => 'draft',
			'post_title'  => 'Author-owned legacy branch',
		)
	);
	update_post_meta( $author_legacy_branch, '_original_post_id', $author_legacy_original );

	$author_branch_query     = new WP_Query();
	$GLOBALS['wp_the_query'] = $author_branch_query;
	$author_branch_query->set( 'post_type', 'post' );
	$admin_ui->filter_branch_view_query( $author_branch_query );
	wbfp_check(
		$author_id === (int) $author_branch_query->get( 'author' ),
		'Existing-branches query explicitly scopes users without edit_others_posts to their own branches'
	);
	$author_branch_query->query( $author_branch_query->query_vars );
	$author_branch_ids = array_map( 'intval', wp_list_pluck( $author_branch_query->posts, 'ID' ) );
	wbfp_check(
		in_array( $author_branch, $author_branch_ids, true )
		&& in_array( $author_legacy_branch, $author_branch_ids, true )
		&& ! in_array( $ui_safe_branch, $author_branch_ids, true ),
		'Existing-branches query returns current and legacy own branches without leaking another author branch'
	);
	$author_views = $admin_ui->branch_views( array() );
	wbfp_check(
		isset( $author_views['wbfp_branches'] )
		&& false !== strpos( $author_views['wbfp_branches'], '(2)' ),
		'Existing-branches view count matches the branches visible to the current author'
	);

	wp_set_current_user( $admin_id );
	wp_update_post(
		array(
			'ID'          => $author_original,
			'post_author' => $admin_id,
			'post_status' => 'private',
		)
	);
	wp_set_current_user( $author_id );
	wbfp_check(
		! current_user_can( 'read_post', $author_original ),
		'Branch author cannot read a private original reassigned to another user'
	);
	$private_original_states = $admin_ui->post_states( array(), get_post( $author_branch ) );
	wbfp_check(
		isset( $private_original_states['wbfp_branch'] )
		&& false !== strpos( $private_original_states['wbfp_branch'], '#' . $author_original )
		&& false === strpos( $private_original_states['wbfp_branch'], 'Author-owned branch source' ),
		'Branch list state does not leak a private original title without read permission'
	);
	wp_set_current_user( $admin_id );

	unset( $_GET['wbfp_view'] );
	$GLOBALS['wp_the_query'] = $previous_wp_query;
	set_current_screen( $previous_screen ? $previous_screen->id : 'front' );

	$previous_post   = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = get_post( $ui_safe_branch );
	ob_start();
	$admin_ui->classic_editor_actions();
	$safe_classic    = (string) ob_get_clean();
	$GLOBALS['post'] = $previous_post;
	wbfp_check( false === strpos( $safe_classic, 'force=1' ) && false !== strpos( $safe_classic, 'Merge into original' ), 'Classic Editor does not force-merge a safe rebase-available state' );

	$ui_conflict_original = wbfp_make_post();
	$ui_conflict_branch   = $branches->create( $ui_conflict_original );
	wbfp_check( ! is_wp_error( $ui_conflict_branch ), 'Create branch for conflicting Classic Editor action test' );
	$ui_conflict_branch = (int) $ui_conflict_branch;
	$created_posts[]    = $ui_conflict_branch;
	wp_update_post(
		array(
			'ID'         => $ui_conflict_original,
			'post_title' => 'Original UI conflict',
		)
	);
	wp_update_post(
		array(
			'ID'         => $ui_conflict_branch,
			'post_title' => 'Branch UI conflict',
		)
	);
	$conflict_actions = $admin_ui->row_actions( array(), get_post( $ui_conflict_branch ) );
	wbfp_check( isset( $conflict_actions['wbfp_review'] ) && ! isset( $conflict_actions['wbfp_merge'] ), 'List row routes true conflicts back to review instead of direct merge' );

	$previous_post   = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = get_post( $ui_conflict_branch );
	ob_start();
	$admin_ui->classic_editor_actions();
	$conflict_classic = (string) ob_get_clean();
	$GLOBALS['post']  = $previous_post;
	wbfp_check( false !== strpos( $conflict_classic, 'force=1' ) && false !== strpos( $conflict_classic, 'Force merge after review' ), 'Classic Editor exposes force merge only for a hard reviewed conflict' );


	// Promised source statuses: private and scheduled originals are branchable.
	$private_original = wbfp_make_post(
		array(
			'post_status' => 'private',
			'post_title'  => 'Private branch source',
		)
	);
	$private_branch   = $branches->create( $private_original );
	wbfp_check( ! is_wp_error( $private_branch ), 'Private original can create a working branch' );
	$private_branch  = (int) $private_branch;
	$created_posts[] = $private_branch;
	wbfp_check( 'draft' === get_post_status( $private_branch ), 'Branch created from a private original is still isolated as draft' );

	$future_original = wbfp_make_post(
		array(
			'post_status'   => 'future',
			'post_title'    => 'Scheduled branch source',
			'post_date'     => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		)
	);
	$future_branch   = $branches->create( $future_original );
	wbfp_check( ! is_wp_error( $future_branch ), 'Scheduled original can create a working branch' );
	$future_branch   = (int) $future_branch;
	$created_posts[] = $future_branch;
	wbfp_check( 'draft' === get_post_status( $future_branch ), 'Branch created from a scheduled original is draft' );

	// Comment and ping status review values on a post type that natively supports them.
	$status_original = wbfp_make_post(
		array(
			'post_title'     => 'Status review source',
			'comment_status' => 'open',
			'ping_status'    => 'open',
		)
	);
	$status_branch   = $branches->create( $status_original );
	wbfp_check( ! is_wp_error( $status_branch ), 'Create branch for comment and ping status review' );
	$status_branch   = (int) $status_branch;
	$created_posts[] = $status_branch;
	wp_update_post(
		array(
			'ID'             => $status_branch,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		)
	);
	$status_review_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $status_branch . '/status' );
	$status_review_request->set_param( 'id', $status_branch );
	$status_review_data   = $rest->status( $status_review_request )->get_data();
	$status_review_values = $status_review_data['review_values'] ?? array();
	$open_status_label    = translate( 'Open' );
	$closed_status_label  = translate( 'Closed' );
	wbfp_check(
		$open_status_label === ( $status_review_values['post.comment_status']['base'] ?? '' )
		&& $closed_status_label === ( $status_review_values['post.comment_status']['branch'] ?? '' ),
		'Merge review exposes readable comment-status values'
	);
	wbfp_check(
		$open_status_label === ( $status_review_values['post.ping_status']['base'] ?? '' )
		&& $closed_status_label === ( $status_review_values['post.ping_status']['branch'] ?? '' ),
		'Merge review exposes readable ping-status values'
	);
	$status_merge = $merges->merge( $status_branch, false );
	wbfp_check( $status_original === $status_merge, 'Comment and ping status branch merges normally' );
	wbfp_check( 'closed' === get_post( $status_original )->comment_status, 'Comment status merges from the reviewed branch value' );
	wbfp_check( 'closed' === get_post( $status_original )->ping_status, 'Ping status merges from the reviewed branch value' );

	// Polylang compatibility: copy the post language, not the shared translation group.
	// These test taxonomies mirror the WordPress taxonomy names used by Polylang.
	foreach ( array( 'language', 'post_translations' ) as $test_taxonomy ) {
		if ( ! taxonomy_exists( $test_taxonomy ) ) {
			register_taxonomy( $test_taxonomy, array( 'post' ), array( 'public' => false ) );
			$created_taxonomies[] = $test_taxonomy;
		}
	}
	$language_term    = wp_insert_term( 'WBFP test language', 'language', array( 'slug' => 'wbfp-test-language' ) );
	$translation_term = wp_insert_term( 'WBFP translation group', 'post_translations', array( 'slug' => 'wbfp-test-translations' ) );
	if ( is_wp_error( $language_term ) || is_wp_error( $translation_term ) ) {
		throw new RuntimeException( 'Could not create multilingual taxonomy fixtures.' );
	}
	$created_terms[] = array( 'taxonomy' => 'language', 'term_id' => (int) $language_term['term_id'] );
	$created_terms[] = array( 'taxonomy' => 'post_translations', 'term_id' => (int) $translation_term['term_id'] );
	$multilingual_original = wbfp_make_post( array( 'post_title' => 'Multilingual source' ) );
	wp_set_object_terms( $multilingual_original, array( (int) $language_term['term_id'] ), 'language' );
	wp_set_object_terms( $multilingual_original, array( (int) $translation_term['term_id'] ), 'post_translations' );
	$multilingual_state = Sync_Service::get_taxonomy_state( $multilingual_original, 'post' );
	wbfp_check( ! isset( $multilingual_state['post_translations'] ), 'Translation-group taxonomy is omitted from editable snapshots' );
	$multilingual_branch = $branches->create( $multilingual_original );
	wbfp_check( ! is_wp_error( $multilingual_branch ), 'Create a branch for a post with Polylang-style taxonomies' );
	$multilingual_branch = (int) $multilingual_branch;
	$created_posts[]     = $multilingual_branch;
	$branch_languages = wp_get_object_terms( $multilingual_branch, 'language', array( 'fields' => 'ids' ) );
	$branch_groups    = wp_get_object_terms( $multilingual_branch, 'post_translations', array( 'fields' => 'ids' ) );
	wbfp_check( array( (int) $language_term['term_id'] ) === array_map( 'intval', $branch_languages ), 'Post language is preserved on the draft branch' );
	wbfp_check( empty( $branch_groups ), 'Draft branch is not attached to the live translation group' );

	$old_base = get_post_meta( $multilingual_branch, Branch_Service::META_BASE_SNAPSHOT, true );
	$old_base['merge']['taxonomies']['post_translations'] = array( (int) $translation_term['term_id'] );
	update_post_meta( $multilingual_branch, Branch_Service::META_BASE_SNAPSHOT, $old_base );
	$normalized_base = $branches->get_base_snapshot( $multilingual_branch );
	wbfp_check( ! isset( $normalized_base['merge']['taxonomies']['post_translations'] ), 'Legacy baseline translation-group terms are ignored in memory' );
	wbfp_check( Branch_Service::CONFLICT_CLEAN === $branches->conflict_state( $multilingual_branch ), 'Legacy baseline does not cause a false translation conflict' );

	wp_update_post( array( 'ID' => $multilingual_branch, 'post_content' => 'Revised multilingual content' ) );
	$multilingual_merge = $merges->merge( $multilingual_branch, false );
	wbfp_check( $multilingual_original === $multilingual_merge, 'Multilingual branch content merges without modifying translation links' );
	$original_groups = wp_get_object_terms( $multilingual_original, 'post_translations', array( 'fields' => 'ids' ) );
	wbfp_check( array( (int) $translation_term['term_id'] ) === array_map( 'intval', $original_groups ), 'Original translation group survives the merge' );

	// Polylang can assign the default language to a new draft before branch
	// taxonomies are synchronized. It also translates category terms on write.
	// The branch language must be set before its category for exact verification.
	$default_language = wp_insert_term( 'WBFP default language', 'language', array( 'slug' => 'wbfp-default-language' ) );
	$local_category   = wp_insert_term( 'WBFP category for local language', 'category', array( 'slug' => 'wbfp-local-category' ) );
	$default_category = wp_insert_term( 'WBFP category for default language', 'category', array( 'slug' => 'wbfp-default-category' ) );
	if ( is_wp_error( $default_language ) || is_wp_error( $local_category ) || is_wp_error( $default_category ) ) {
		throw new RuntimeException( 'Could not create translated-category test fixtures.' );
	}
	$created_terms[] = array( 'taxonomy' => 'language', 'term_id' => (int) $default_language['term_id'] );
	$created_terms[] = array( 'taxonomy' => 'category', 'term_id' => (int) $local_category['term_id'] );
	$created_terms[] = array( 'taxonomy' => 'category', 'term_id' => (int) $default_category['term_id'] );
	$localized_source = wbfp_make_post( array( 'post_title' => 'Translated category original' ) );
	wp_set_object_terms( $localized_source, array( (int) $language_term['term_id'] ), 'language' );
	wp_set_object_terms( $localized_source, array( (int) $local_category['term_id'] ), 'category' );

	$default_language_on_draft = static function ( $post_id, $post ) use ( $default_language ) {
		if ( 'post' !== $post->post_type || 'draft' !== $post->post_status ) {
			return;
		}
		$languages = wp_get_object_terms( $post_id, 'language', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $languages ) && empty( $languages ) ) {
			wp_set_object_terms( $post_id, array( (int) $default_language['term_id'] ), 'language' );
		}
	};
	$translating_category = false;
	$translate_category_to_post_language = static function ( $post_id, $terms, $tt_ids, $taxonomy ) use ( $language_term, $default_language, $local_category, $default_category, &$translating_category ) {
		if ( $translating_category || 'category' !== $taxonomy || ! in_array( (int) $local_category['term_id'], array_map( 'intval', (array) $terms ), true ) ) {
			return;
		}
		$languages = wp_get_object_terms( $post_id, 'language', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $languages ) && in_array( (int) $default_language['term_id'], array_map( 'intval', $languages ), true ) ) {
			$translating_category = true;
			wp_set_object_terms( $post_id, array( (int) $default_category['term_id'] ), 'category', false );
			$translating_category = false;
		}
	};
	add_action( 'save_post', $default_language_on_draft, 10, 2 );
	add_action( 'set_object_terms', $translate_category_to_post_language, 10, 4 );
	$localized_branch = $branches->create( $localized_source );
	remove_action( 'set_object_terms', $translate_category_to_post_language, 10 );
	remove_action( 'save_post', $default_language_on_draft, 10 );
	wbfp_check( ! is_wp_error( $localized_branch ), 'Translated category branch creates successfully despite the draft default language' );
	$localized_branch = (int) $localized_branch;
	$created_posts[]  = $localized_branch;
	$localized_languages = wp_get_object_terms( $localized_branch, 'language', array( 'fields' => 'ids' ) );
	$localized_categories = wp_get_object_terms( $localized_branch, 'category', array( 'fields' => 'ids' ) );
	wbfp_check( array( (int) $language_term['term_id'] ) === array_map( 'intval', $localized_languages ), 'Language is synchronized before translated category assignments' );
	wbfp_check( array( (int) $local_category['term_id'] ) === array_map( 'intval', $localized_categories ), 'Polylang-style category translation does not replace the intended term' );
	wbfp_check( Branch_Service::CONFLICT_CLEAN === $branches->conflict_state( $localized_branch ), 'Localized category branch starts clean and can be reviewed' );

	// Custom post type, custom taxonomy, custom meta and featured-image metadata.
	register_post_type(
		'wbfp_story',
		array(
			'public'          => true,
			'show_in_rest'    => true,
			'supports'        => array( 'title', 'editor', 'excerpt', 'thumbnail' ),
			'capability_type' => 'post',
			'map_meta_cap'    => true,
		)
	);
	register_taxonomy(
		'wbfp_topic',
		array( 'wbfp_story' ),
		array(
			'public'       => true,
			'show_in_rest' => true,
			'hierarchical' => false,
		)
	);
	$topic = wp_insert_term( 'Branch taxonomy topic', 'wbfp_topic' );
	if ( is_wp_error( $topic ) ) {
		throw new RuntimeException( $topic->get_error_message() );
	}
	$created_terms[] = array(
		'taxonomy' => 'wbfp_topic',
		'term_id'  => (int) $topic['term_id'],
	);

	$thumb_a = wp_insert_attachment(
		array(
			'post_title'     => 'Featured image A',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/jpeg',
		)
	);
	$thumb_b = wp_insert_attachment(
		array(
			'post_title'     => 'Featured image B',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image/jpeg',
		)
	);
	if ( is_wp_error( $thumb_a ) || is_wp_error( $thumb_b ) ) {
		throw new RuntimeException( 'Could not create attachment fixtures.' );
	}
	$thumb_a = wbfp_track_post( (int) $thumb_a );
	$thumb_b = wbfp_track_post( (int) $thumb_b );
	update_post_meta( $thumb_a, '_wp_attached_file', '2026/09/featured-image-a.jpg' );
	update_post_meta(
		$thumb_a,
		'_wp_attachment_metadata',
		array(
			'width'  => 1200,
			'height' => 800,
			'file'   => '2026/09/featured-image-a.jpg',
			'sizes'  => array(
				'thumbnail' => array(
					'file'      => 'featured-image-a-150x150.jpg',
					'width'     => 150,
					'height'    => 150,
					'mime-type' => 'image/jpeg',
				),
			),
		)
	);
	update_post_meta( $thumb_b, '_wp_attached_file', '2026/09/featured-image-b.jpg' );
	update_post_meta(
		$thumb_b,
		'_wp_attachment_metadata',
		array(
			'width'  => 1200,
			'height' => 800,
			'file'   => '2026/09/featured-image-b.jpg',
			'sizes'  => array(
				'thumbnail' => array(
					'file'      => 'featured-image-b-150x150.jpg',
					'width'     => 150,
					'height'    => 150,
					'mime-type' => 'image/jpeg',
				),
			),
		)
	);

	$cpt_original = wbfp_make_post(
		array(
			'post_type'    => 'wbfp_story',
			'post_title'   => 'Custom story',
			'post_content' => 'Custom story original content',
		)
	);
	update_post_meta( $cpt_original, 'wbfp_custom_meta', 'custom-meta-base' );
	update_post_meta( $cpt_original, 'wbfp_remove_meta', 'remove-me-on-branch' );
	add_post_meta( $cpt_original, 'wbfp_multi_meta', 'multi-one' );
	add_post_meta( $cpt_original, 'wbfp_multi_meta', 'multi-two' );
	update_post_meta( $cpt_original, '_thumbnail_id', $thumb_a );
	wp_set_object_terms( $cpt_original, array( (int) $topic['term_id'] ), 'wbfp_topic', false );

	$cpt_branch = $branches->create( $cpt_original );
	wbfp_check( ! is_wp_error( $cpt_branch ), 'Supported custom post type creates a branch through the normal service' );
	$cpt_branch      = (int) $cpt_branch;
	$created_posts[] = $cpt_branch;
	wbfp_check( 'wbfp_story' === get_post_type( $cpt_branch ), 'Custom post type identity is retained on the branch' );
	wbfp_check( 'custom-meta-base' === get_post_meta( $cpt_branch, 'wbfp_custom_meta', true ), 'Custom post metadata is copied to the branch' );
	wbfp_check( 'remove-me-on-branch' === get_post_meta( $cpt_branch, 'wbfp_remove_meta', true ), 'Removable custom metadata is copied to the branch' );
	wbfp_check( array( 'multi-one', 'multi-two' ) === array_values( get_post_meta( $cpt_branch, 'wbfp_multi_meta', false ) ), 'Multi-value metadata is copied without collapsing values' );
	wbfp_check( $thumb_a === (int) get_post_meta( $cpt_branch, '_thumbnail_id', true ), 'Featured-image attachment ID is copied to the branch' );
	$cpt_branch_terms = wp_get_object_terms( $cpt_branch, 'wbfp_topic', array( 'fields' => 'ids' ) );
	wbfp_check( array( (int) $topic['term_id'] ) === array_map( 'intval', $cpt_branch_terms ), 'Custom taxonomy assignment is copied to the branch' );

	wp_update_post(
		array(
			'ID'            => $cpt_branch,
			'post_content'  => 'Custom story branch content',
			'menu_order'    => 7,
			'post_password' => 'super-secret-test',
		)
	);
	update_post_meta( $cpt_branch, 'wbfp_custom_meta', 'custom-meta-branch' );
	delete_post_meta( $cpt_branch, 'wbfp_remove_meta' );
	delete_post_meta( $cpt_branch, 'wbfp_multi_meta' );
	add_post_meta( $cpt_branch, 'wbfp_multi_meta', 'multi-three' );
	add_post_meta( $cpt_branch, 'wbfp_multi_meta', 'multi-four' );
	update_post_meta( $cpt_branch, '_thumbnail_id', $thumb_b );
	wp_set_object_terms( $cpt_branch, array(), 'wbfp_topic', false );

	$cpt_status_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $cpt_branch . '/status' );
	$cpt_status_request->set_param( 'id', $cpt_branch );
	$cpt_status    = $rest->status( $cpt_status_request )->get_data();
	$review_values = $cpt_status['review_values'] ?? array();
	wbfp_check(
		isset( $review_values['taxonomies.wbfp_topic'] )
		&& false !== strpos( $review_values['taxonomies.wbfp_topic']['base'], 'Branch taxonomy topic' )
		&& '—' === $review_values['taxonomies.wbfp_topic']['branch'],
		'Merge review exposes readable taxonomy term changes'
	);
	wbfp_check(
		isset( $review_values['meta._thumbnail_id'] )
		&& false !== strpos( $review_values['meta._thumbnail_id']['base'], 'Featured image A' )
		&& false !== strpos( $review_values['meta._thumbnail_id']['branch'], 'Featured image B' ),
		'Merge review exposes readable featured-image identity changes'
	);
	wbfp_check(
		! empty( $review_values['meta._thumbnail_id']['base_preview_url'] )
		&& ! empty( $review_values['meta._thumbnail_id']['branch_preview_url'] )
		&& $review_values['meta._thumbnail_id']['base_preview_url'] !== $review_values['meta._thumbnail_id']['branch_preview_url'],
		'Merge review exposes distinct thumbnail preview URLs when image data is available'
	);
	wbfp_check(
		'7' === ( $review_values['post.menu_order']['branch'] ?? '' ),
		'Merge review exposes menu-order values'
	);
	wbfp_check(
		'••••••' === ( $review_values['post.post_password']['branch'] ?? '' )
		&& false === strpos( wp_json_encode( $review_values ), 'super-secret-test' ),
		'Merge review masks post passwords instead of exposing them through REST'
	);
	wbfp_check(
		! isset( $review_values['meta.wbfp_custom_meta'] ),
		'Merge review keeps arbitrary custom-meta values private'
	);

	$cpt_merge = $merges->merge( $cpt_branch, false );
	wbfp_check( $cpt_original === $cpt_merge, 'Custom post type branch merges normally' );
	wbfp_check( 'Custom story branch content' === get_post( $cpt_original )->post_content, 'Custom post type editorial content merges' );
	wbfp_check( 'custom-meta-branch' === get_post_meta( $cpt_original, 'wbfp_custom_meta', true ), 'Custom metadata changes merge back to the original' );
	wbfp_check( ! metadata_exists( 'post', $cpt_original, 'wbfp_remove_meta' ), 'Removing custom metadata on the branch removes it from the original on merge' );
	wbfp_check( array( 'multi-three', 'multi-four' ) === array_values( get_post_meta( $cpt_original, 'wbfp_multi_meta', false ) ), 'Multi-value metadata is replaced exactly during merge' );
	wbfp_check( ! metadata_exists( 'post', $cpt_original, Branch_Service::META_ORIGINAL_ID ), 'Branch relationship metadata never leaks onto the original' );
	wbfp_check( $thumb_b === (int) get_post_meta( $cpt_original, '_thumbnail_id', true ), 'Featured-image metadata merges without changing attachment identity' );
	$cpt_original_terms = wp_get_object_terms( $cpt_original, 'wbfp_topic', array( 'fields' => 'ids' ) );
	wbfp_check( empty( $cpt_original_terms ), 'Clearing a custom taxonomy on the branch clears it on merge' );


	// Block-aware merge: preserve independent Gutenberg edits; refuse ambiguous work.
	$parts      = array(
		'<!-- wp:paragraph --><p>Alpha unique</p><!-- /wp:paragraph -->',
		'<!-- wp:paragraph --><p>Bravo unique</p><!-- /wp:paragraph -->',
		'<!-- wp:paragraph --><p>Charlie unique</p><!-- /wp:paragraph -->',
		'<!-- wp:paragraph --><p>Delta unique</p><!-- /wp:paragraph -->',
	);
	$block_base = serialize_blocks( parse_blocks( implode( "\n\n", $parts ) ) );
	$block_orig = str_replace( 'Alpha unique', 'Alpha changed publicly', $block_base );
	$block_work = str_replace( 'Delta unique', 'Delta changed in branch', $block_base );
	$combined   = \WP_Branches_For_Post\Block_Merge::merge( $block_base, $block_orig, $block_work );
	wbfp_check( is_string( $combined ) && str_contains( $combined, 'Alpha changed publicly' ) && str_contains( $combined, 'Delta changed in branch' ), 'Separate Gutenberg block edits auto-merge without dropping either change' );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( $block_base, $block_orig, str_replace( 'Alpha unique', 'Alpha conflicting branch', $block_base ) ), 'Overlapping Gutenberg changes remain conflicts' );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( 'freeform content', 'public edited freeform', 'branch edited freeform' ), 'Freeform content is never auto-merged' );
	$moved = serialize_blocks( parse_blocks( implode( "\n\n", array( $parts[2], $parts[1], $parts[0], $parts[3] ) ) ) );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( $block_base, $moved, $block_work ), 'Reordered baseline Gutenberg blocks are not silently merged' );
	$duplicate_base = serialize_blocks( parse_blocks( implode( "\n\n", array( $parts[0], $parts[0], $parts[2] ) ) ) );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( $duplicate_base, str_replace( 'Alpha unique', 'Public alpha', $duplicate_base ), str_replace( 'Charlie unique', 'Branch charlie', $duplicate_base ) ), 'Ambiguous repeated block identities refuse auto-merge' );

	$group_base        = serialize_blocks( parse_blocks( "<!-- wp:group {\"layout\":{\"type\":\"constrained\"}} -->\n<div class=\"wp-block-group\">" . implode( "\n\n", array( $parts[0], $parts[1], $parts[2] ) ) . "</div>\n<!-- /wp:group -->" ) );
	$group_orig        = str_replace( 'Alpha unique', 'Alpha public inside group', $group_base );
	$group_branch      = str_replace( 'Charlie unique', 'Charlie branch inside group', $group_base );
	$group_merged      = \WP_Branches_For_Post\Block_Merge::merge( $group_base, $group_orig, $group_branch );
	wbfp_check( is_string( $group_merged ) && str_contains( $group_merged, 'Alpha public inside group' ) && str_contains( $group_merged, 'Charlie branch inside group' ), 'Independent edits inside the same core/group container auto-merge' );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( $group_base, $group_orig, str_replace( 'Alpha unique', 'Alpha conflicting inside group', $group_base ) ), 'Overlapping edits inside the same core/group container remain conflicts' );
	$group_attr_change = str_replace( '{"layout":{"type":"constrained"}}', '{"layout":{"type":"default"}}', $group_base );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( $group_base, $group_attr_change, $group_branch ), 'Container attribute changes alongside inner edits remain conflicts' );
	$columns_base      = serialize_blocks(
		parse_blocks(
			"<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">" . $parts[0] . "\n\n" . $parts[1] . "</div>\n<!-- /wp:column -->\n\n<!-- wp:column -->\n<div class=\"wp-block-column\">" . $parts[2] . "\n\n" . $parts[3] . "</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->"
		)
	);
	$columns_merged    = \WP_Branches_For_Post\Block_Merge::merge(
		$columns_base,
		str_replace( 'Alpha unique', 'Column one public', $columns_base ),
		str_replace( 'Delta unique', 'Column two branch', $columns_base )
	);
	wbfp_check( is_string( $columns_merged ) && str_contains( $columns_merged, 'Column one public' ) && str_contains( $columns_merged, 'Column two branch' ), 'Independent edits across nested core/columns auto-merge' );
	$synced_group_base = serialize_blocks( parse_blocks( "<!-- wp:group -->\n<div class=\"wp-block-group\">" . $parts[0] . "\n\n<!-- wp:block {\"ref\":42} /-->\n\n" . $parts[2] . "</div>\n<!-- /wp:group -->" ) );
	wbfp_check( null === \WP_Branches_For_Post\Block_Merge::merge( $synced_group_base, str_replace( 'Alpha unique', 'Alpha public', $synced_group_base ), str_replace( 'Charlie unique', 'Charlie branch', $synced_group_base ) ), 'Container with nested synced pattern still refuses auto-merge' );

	$block_original_id = wbfp_make_post( array( 'post_content' => $block_base ) );
	$block_branch_id   = $branches->create( $block_original_id );
	wbfp_check( ! is_wp_error( $block_branch_id ), 'Create a branch for block-aware merge integration' );
	$block_branch_id = (int) $block_branch_id;
	$created_posts[] = $block_branch_id;
	wp_update_post(
		array(
			'ID'           => $block_original_id,
			'post_content' => $block_orig,
		)
	);
	wp_update_post(
		array(
			'ID'           => $block_branch_id,
			'post_content' => $block_work,
		)
	);
	$block_analysis = $branches->analyze_branch( $block_branch_id );
	wbfp_check( empty( $block_analysis['analysis']['conflicts'] ) && in_array( 'post.post_content', $block_analysis['analysis']['auto_merged_fields'] ?? array(), true ), 'Branch review identifies independently edited post_content as auto-mergeable' );
	wbfp_check( $block_original_id === $merges->merge( $block_branch_id, false ), 'Block-aware merge succeeds without force' );
	$block_saved = get_post( $block_original_id )->post_content;
	wbfp_check( str_contains( $block_saved, 'Alpha changed publicly' ) && str_contains( $block_saved, 'Delta changed in branch' ), 'Merged WordPress post contains both independent block changes' );

	$rebase_block_original = wbfp_make_post( array( 'post_content' => $block_base ) );
	$rebase_block_branch   = $branches->create( $rebase_block_original );
	wbfp_check( ! is_wp_error( $rebase_block_branch ), 'Create block-aware rebase branch' );
	$rebase_block_branch = (int) $rebase_block_branch;
	$created_posts[]     = $rebase_block_branch;
	wp_update_post(
		array(
			'ID'           => $rebase_block_original,
			'post_content' => $block_orig,
		)
	);
	wp_update_post(
		array(
			'ID'           => $rebase_block_branch,
			'post_content' => $block_work,
		)
	);
	wbfp_check( $rebase_block_branch === $branches->rebase( $rebase_block_branch ), 'Independent Gutenberg changes can be rebased safely' );
	$block_rebased = get_post( $rebase_block_branch )->post_content;
	wbfp_check( str_contains( $block_rebased, 'Alpha changed publicly' ) && str_contains( $block_rebased, 'Delta changed in branch' ), 'Rebased Gutenberg content preserves both versions' );

	// Third-party SEO metadata is synchronized as ordinary post meta.
	$seo_original = wbfp_make_post();
	update_post_meta( $seo_original, '_yoast_wpseo_title', 'SEO baseline title' );
	update_post_meta( $seo_original, '_yoast_wpseo_metadesc', 'SEO baseline description' );
	$seo_branch = $branches->create( $seo_original );
	wbfp_check( ! is_wp_error( $seo_branch ), 'Create branch with Yoast SEO post metadata' );
	$seo_branch      = (int) $seo_branch;
	$created_posts[] = $seo_branch;
	wbfp_check( 'SEO baseline title' === get_post_meta( $seo_branch, '_yoast_wpseo_title', true ), 'Yoast SEO title is copied to the branch' );
	update_post_meta( $seo_branch, '_yoast_wpseo_title', 'SEO branch title' );
	update_post_meta( $seo_original, '_yoast_wpseo_metadesc', 'SEO updated original description' );
	wbfp_check( $seo_original === $merges->merge( $seo_branch, false ), 'Disjoint Yoast SEO metadata edits merge cleanly' );
	wbfp_check( 'SEO branch title' === get_post_meta( $seo_original, '_yoast_wpseo_title', true ) && 'SEO updated original description' === get_post_meta( $seo_original, '_yoast_wpseo_metadesc', true ), 'Yoast SEO field-level merge preserves both edits' );


	// Third-party builder/ACF storage compatibility: field-level merge of serialized metadata.
	$builder_original = wbfp_make_post();
	update_post_meta( $builder_original, '_elementor_data', '[{"id":"builder-one","elType":"widget"}]' );
	update_post_meta( $builder_original, 'acf_intro', 'Base ACF value' );
	update_post_meta( $builder_original, '_acf_intro', 'field_wbfp_test' );
	$builder_branch = $branches->create( $builder_original );
	wbfp_check( ! is_wp_error( $builder_branch ), 'Create post branch with builder and ACF metadata' );
	$builder_branch  = (int) $builder_branch;
	$created_posts[] = $builder_branch;
	wbfp_check( get_post_meta( $builder_original, '_elementor_data', true ) === get_post_meta( $builder_branch, '_elementor_data', true ), 'Page-builder JSON data is copied byte-for-byte' );
	update_post_meta( $builder_original, 'acf_intro', 'Public ACF edit' );
	update_post_meta( $builder_branch, '_elementor_data', '[{"id":"builder-two","elType":"widget"}]' );
	wbfp_check( $builder_original === $merges->merge( $builder_branch, false ), 'Independent builder and ACF metadata merge' );
	wbfp_check( 'Public ACF edit' === get_post_meta( $builder_original, 'acf_intro', true ) && str_contains( (string) get_post_meta( $builder_original, '_elementor_data', true ), 'builder-two' ), 'Builder and ACF changes both survive' );

	// 2.3 field-level conflict choices: every reviewed conflict requires an
	// explicit original/branch selection; original-only edits survive.
	$choice_original = wbfp_make_post();
	$choice_branch   = $branches->create( $choice_original );
	wbfp_check( ! is_wp_error( $choice_branch ), 'Create selective merge candidate' );
	$choice_branch   = (int) $choice_branch;
	$created_posts[] = $choice_branch;
	wp_update_post(
		array(
			'ID'           => $choice_original,
			'post_title'   => 'Original latest title',
			'post_excerpt' => 'Original latest excerpt',
			'post_content' => 'Original-only new content',
		)
	);
	wp_update_post(
		array(
			'ID'           => $choice_branch,
			'post_title'   => 'Branch proposed title',
			'post_excerpt' => 'Branch proposed excerpt',
		)
	);
	$choice_analysis = $branches->analyze_branch( $choice_branch );
	wbfp_check( 2 === count( $choice_analysis['analysis']['conflicts'] ), 'Two independent conflicting post fields are detected' );
	$only_one = Sync_Service::merged_snapshot(
		$choice_analysis['base'],
		$choice_analysis['original'],
		$choice_analysis['branch'],
		false,
		array( 'post.post_title' => 'branch' )
	);
	wbfp_check( is_wp_error( $only_one ) && 'wbfp_invalid_resolutions' === $only_one->get_error_code(), 'Partial conflict resolution is rejected' );
	$invalid_key = Sync_Service::merged_snapshot(
		$choice_analysis['base'],
		$choice_analysis['original'],
		$choice_analysis['branch'],
		false,
		array(
			'post.post_title'   => 'branch',
			'post.post_excerpt' => 'original',
			'meta.secret'       => 'branch',
		)
	);
	wbfp_check( is_wp_error( $invalid_key ) && 'wbfp_invalid_resolutions' === $invalid_key->get_error_code(), 'Unreviewed metadata choices are rejected' );
	$invalid_choice = Sync_Service::merged_snapshot(
		$choice_analysis['base'],
		$choice_analysis['original'],
		$choice_analysis['branch'],
		false,
		array(
			'post.post_title'   => 'branch',
			'post.post_excerpt' => 'delete',
		)
	);
	wbfp_check( is_wp_error( $invalid_choice ), 'Unknown resolution choices are rejected' );
	$choice_status_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $choice_branch . '/status' );
	$choice_status_request->set_param( 'id', $choice_branch );
	$choice_status  = $rest->status( $choice_status_request )->get_data();
	$choice_token   = $choice_status['review_token'];
	$choice_request = new WP_REST_Request( 'POST', '/wbfp/v1/branches/' . $choice_branch . '/merge' );
	$choice_request->set_param( 'id', $choice_branch );
	$choice_request->set_param( 'review_token', $choice_token );
	$choice_request->set_param(
		'conflict_resolutions',
		array(
			'post.post_title'   => 'branch',
			'post.post_excerpt' => 'original',
		)
	);
	$choice_result = $rest->merge_branch( $choice_request );
	wbfp_check( ! is_wp_error( $choice_result ), 'Reviewed field choices merge through protected REST endpoint' );
	$merged_choice = get_post( $choice_original );
	wbfp_check( 'Branch proposed title' === $merged_choice->post_title && 'Original latest excerpt' === $merged_choice->post_excerpt, 'Each conflicting field uses exactly its selected side' );
	wbfp_check( 'Original-only new content' === $merged_choice->post_content && 'trash' === get_post_status( $choice_branch ), 'Original-only content survives selective merge and branch is retired' );

	$stale_original = wbfp_make_post();
	$stale_branch   = $branches->create( $stale_original );
	wbfp_check( ! is_wp_error( $stale_branch ), 'Create stale-selection candidate' );
	$stale_branch    = (int) $stale_branch;
	$created_posts[] = $stale_branch;
	wp_update_post(
		array(
			'ID'         => $stale_original,
			'post_title' => 'Original review title',
		)
	);
	wp_update_post(
		array(
			'ID'         => $stale_branch,
			'post_title' => 'Branch review title',
		)
	);
	$stale_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $stale_branch . '/status' );
	$stale_request->set_param( 'id', $stale_branch );
	$stale_token = $rest->status( $stale_request )->get_data()['review_token'];
	wp_update_post(
		array(
			'ID'         => $stale_original,
			'post_title' => 'Original title changed after review',
		)
	);
	$stale_merge_request = new WP_REST_Request( 'POST', '/wbfp/v1/branches/' . $stale_branch . '/merge' );
	$stale_merge_request->set_param( 'id', $stale_branch );
	$stale_merge_request->set_param( 'review_token', $stale_token );
	$stale_merge_request->set_param( 'conflict_resolutions', array( 'post.post_title' => 'branch' ) );
	$stale_choice_result = $rest->merge_branch( $stale_merge_request );
	wbfp_check( is_wp_error( $stale_choice_result ) && 'wbfp_review_state_changed' === $stale_choice_result->get_error_code(), 'Stale field selections cannot merge changed content' );
	wbfp_check( 'Original title changed after review' === get_post( $stale_original )->post_title, 'Stale selection does not overwrite the public post' );

	// Team review: independent approver, exact snapshot binding and optional policy gate.
	$approval_original = wbfp_make_post();
	$approval_branch   = $branches->create( $approval_original );
	wbfp_check( ! is_wp_error( $approval_branch ), 'Create candidate for required team review' );
	$approval_branch = (int) $approval_branch;
	$created_posts[] = $approval_branch;
	$workflow        = new \WP_Branches_For_Post\Workflow_Service( $branches, $merges );
	$workflow_hooks  = array();
	$hook_recorders  = array();
	foreach ( array( 'wbfp_workflow_review_requested', 'wbfp_workflow_approved', 'wbfp_workflow_changes_requested', 'wbfp_workflow_scheduled', 'wbfp_scheduled_merge_failed' ) as $hook_name ) {
		$hook_recorders[ $hook_name ] = static function () use ( &$workflow_hooks, $hook_name ) {
			$workflow_hooks[ $hook_name ][] = func_get_args();
		};
		add_action( $hook_name, $hook_recorders[ $hook_name ], 10, 4 );
	}
	$empty_review    = $workflow->request_review( $approval_branch );
	wbfp_check( is_wp_error( $empty_review ) && 'wbfp_review_no_changes' === $empty_review->get_error_code(), 'Unmodified branches cannot create pointless approval requests' );
	wp_update_post(
		array(
			'ID'           => $approval_branch,
			'post_content' => 'Proposed approved change',
		)
	);
	$merges->set_workflow( $workflow );
	$require_approval = static function () {
		return true;
	};
	add_filter( 'wbfp_require_approval', $require_approval, 10, 3 );
	$approval_blocked = $merges->merge( $approval_branch, false );
	wbfp_check( is_wp_error( $approval_blocked ) && 'wbfp_approval_required' === $approval_blocked->get_error_code(), 'Approval policy blocks unreviewed direct merges' );
	wbfp_check( true === $workflow->request_review( $approval_branch ), 'Working editor requests independent review' );
	wp_update_post(
		array(
			'ID'           => $approval_branch,
			'post_content' => 'Changed after request before review',
		)
	);
	$pending_change = $workflow->decide( $approval_branch, true );
	wbfp_check( is_wp_error( $pending_change ) && 'wbfp_review_denied' === $pending_change->get_error_code(), 'Branch author still cannot approve a changed pending review' );
	wp_set_current_user( $admin_id );
	wbfp_check( true === $workflow->request_review( $approval_branch ), 'Submit updated review state after content changes' );
	$self_decision = $workflow->decide( $approval_branch, true );
	wbfp_check( is_wp_error( $self_decision ) && 'wbfp_review_denied' === $self_decision->get_error_code(), 'Branch creator cannot self-approve' );
	$reviewer_id = wp_create_user( 'wbfp-reviewer-' . wp_generate_password( 8, false, false ), wp_generate_password( 20 ), 'wbfp-reviewer-' . wp_generate_password( 8, false, false ) . '@example.test' );
	if ( is_wp_error( $reviewer_id ) ) {
		throw new RuntimeException( $reviewer_id->get_error_message() );
	}
	$created_users[] = (int) $reviewer_id;
	( new WP_User( (int) $reviewer_id ) )->set_role( 'editor' );
	wp_update_post(
		array(
			'ID'           => $approval_original,
			'post_excerpt' => 'Changed while review was pending',
		)
	);
	wp_set_current_user( (int) $reviewer_id );
	$stale_pending = $workflow->decide( $approval_branch, true );
	wbfp_check( is_wp_error( $stale_pending ) && 'wbfp_review_state_changed' === $stale_pending->get_error_code(), 'A requested review becomes stale after concurrent edits' );
	wp_set_current_user( $admin_id );
	wbfp_check( true === $workflow->request_review( $approval_branch ), 'Resubmit review after original changes' );
	wp_set_current_user( (int) $reviewer_id );
	wbfp_check( true === $workflow->decide( $approval_branch, true, 'Reviewed these changes' ), 'Separate editor approves the exact requested state' );
	wp_set_current_user( $admin_id );
	wbfp_check( $workflow->is_approved( $approval_branch ), 'Fresh approval validates against current content' );
	( new WP_User( (int) $reviewer_id ) )->set_role( 'subscriber' );
	wbfp_check( ! $workflow->is_approved( $approval_branch ), 'Revoking reviewer permission invalidates approval' );
	( new WP_User( (int) $reviewer_id ) )->set_role( 'editor' );
	wbfp_check( $workflow->is_approved( $approval_branch ), 'Restored reviewer permission allows the unchanged approval' );
	wp_update_post(
		array(
			'ID'           => $approval_branch,
			'post_content' => 'Altered after approval',
		)
	);
	wbfp_check( ! $workflow->is_approved( $approval_branch ), 'Changing branch content invalidates previous approval' );
	$stale_merge = $merges->merge( $approval_branch, false );
	wbfp_check( is_wp_error( $stale_merge ) && 'wbfp_approval_required' === $stale_merge->get_error_code(), 'Outdated approval cannot be bypassed by direct merge' );
	wbfp_check( true === $workflow->request_review( $approval_branch ), 'Updated content can be resubmitted' );
	wp_set_current_user( (int) $reviewer_id );
	wbfp_check( true === $workflow->decide( $approval_branch, true ), 'Independent reviewer accepts resubmitted content' );
	wp_set_current_user( $admin_id );
	wbfp_check( $approval_original === $merges->merge( $approval_branch, false ), 'Approved content merges without replacing original identity' );
	wbfp_check( ! metadata_exists( 'post', $approval_original, \WP_Branches_For_Post\Workflow_Service::META_REVIEW_TOKEN ), 'Approval bookkeeping never leaks onto the original' );
	wbfp_check( ! metadata_exists( 'post', $approval_original, \WP_Branches_For_Post\Workflow_Service::META_REQUEST_TOKEN ), 'Review request fingerprints are also excluded from the public post' );

	// The person who requests a review is not independent, even if someone else created the branch.
	$second_reviewer_id = wp_create_user( 'wbfp-second-' . wp_generate_password( 8, false, false ), wp_generate_password( 20 ), 'wbfp-second-' . wp_generate_password( 8, false, false ) . '@example.test' );
	$created_users[]    = (int) $second_reviewer_id;
	( new WP_User( (int) $second_reviewer_id ) )->set_role( 'editor' );
	$requester_original = wbfp_make_post();
	$requester_branch   = (int) $branches->create( $requester_original );
	$created_posts[]    = $requester_branch;
	wp_set_current_user( (int) $reviewer_id );
	wp_update_post(
		array(
			'ID'           => $requester_branch,
			'post_content' => 'Edited by someone other than the creator',
		)
	);
	wbfp_check( true === $workflow->request_review( $requester_branch ), 'A non-creator can request review' );
	wbfp_check( ! $workflow->can_review( $requester_branch ), 'The review requester is not offered approval' );
	$requester_decision = $workflow->decide( $requester_branch, true );
	wbfp_check( is_wp_error( $requester_decision ) && 'wbfp_review_denied' === $requester_decision->get_error_code(), 'The review requester cannot approve their own request' );
	wp_set_current_user( (int) $second_reviewer_id );
	wbfp_check( true === $workflow->decide( $requester_branch, true ), 'A third editor can approve the request' );
	wbfp_check( $workflow->is_approved( $requester_branch ), 'Third-party approval is valid' );
	update_post_meta( $requester_branch, \WP_Branches_For_Post\Workflow_Service::META_REVIEW_BY, (int) $reviewer_id );
	wbfp_check( ! $workflow->is_approved( $requester_branch ), 'A stored self-approval by the requester is no longer honored' );
	wp_set_current_user( $admin_id );

	// Merge review must not reveal an attachment the current user cannot read.
	$limited_id      = wp_create_user( 'wbfp-author-' . wp_generate_password( 8, false, false ), wp_generate_password( 20 ), 'wbfp-author-' . wp_generate_password( 8, false, false ) . '@example.test' );
	$created_users[] = (int) $limited_id;
	( new WP_User( (int) $limited_id ) )->set_role( 'author' );
	$hidden_parent   = wbfp_make_post( array( 'post_status' => 'private' ) );
	$hidden_image    = wbfp_make_post(
		array(
			'post_title'     => 'Confidential image title',
			'post_status'    => 'inherit',
			'post_type'      => 'attachment',
			'post_parent'    => $hidden_parent,
			'post_mime_type' => 'image/jpeg',
		)
	);
	$author_original = wbfp_make_post( array( 'post_author' => (int) $limited_id ) );
	wp_set_current_user( (int) $limited_id );
	$author_branch   = (int) $branches->create( $author_original );
	$created_posts[] = $author_branch;
	update_post_meta( $author_branch, '_thumbnail_id', $hidden_image );
	$image_request = new WP_REST_Request( 'GET', '/wbfp/v1/posts/' . $author_branch . '/status' );
	$image_request->set_param( 'id', $author_branch );
	$image_review = $rest->status( $image_request )->get_data()['review_values']['meta._thumbnail_id'];
	wbfp_check( '#' . $hidden_image === $image_review['branch'] && '' === $image_review['branch_preview_url'], 'Unreadable featured image is shown only by ID' );
	wp_set_current_user( $admin_id );
	$image_review = $rest->status( $image_request )->get_data()['review_values']['meta._thumbnail_id'];
	wbfp_check( str_contains( $image_review['branch'], 'Confidential image title' ), 'Users who can read the attachment still see its title' );

	// 2.3: reviewers approve an exact conflict-resolution proposal, not just
	// the underlying document. No actor may substitute unreviewed choices.
	$reviewed_original = wbfp_make_post();
	$reviewed_branch   = $branches->create( $reviewed_original );
	wbfp_check( ! is_wp_error( $reviewed_branch ), 'Create protected selective-review candidate' );
	$reviewed_branch = (int) $reviewed_branch;
	$created_posts[] = $reviewed_branch;
	wp_update_post(
		array(
			'ID'           => $reviewed_original,
			'post_title'   => 'Reviewed original title',
			'post_excerpt' => 'Reviewed original excerpt',
		)
	);
	wp_update_post(
		array(
			'ID'           => $reviewed_branch,
			'post_title'   => 'Reviewed branch title',
			'post_excerpt' => 'Reviewed branch excerpt',
		)
	);
	$reviewed_choices  = array(
		'post.post_title'   => 'branch',
		'post.post_excerpt' => 'original',
	);
	$incomplete_review = $workflow->request_review( $reviewed_branch );
	wbfp_check( is_wp_error( $incomplete_review ) && 'wbfp_review_resolution_invalid' === $incomplete_review->get_error_code(), 'Mandatory review rejects unresolved conflicting paths' );
	wbfp_check( true === $workflow->request_review( $reviewed_branch, $reviewed_choices ), 'Author requests an exact reviewed resolution proposal' );
	$proposal_status = new WP_REST_Request( 'GET', '/wbfp/v1/branches/' . $reviewed_branch . '/workflow' );
	$proposal_status->set_param( 'id', $reviewed_branch );
	$public_proposal = $workflow->rest_status( $proposal_status )->get_data();
	wbfp_check( $reviewed_choices === $public_proposal['proposed_resolutions'], 'Reviewer can inspect the selected conflict choices in REST status' );
	$editor_review = $workflow->decide( $reviewed_branch, true );
	wbfp_check( is_wp_error( $editor_review ) && 'wbfp_review_denied' === $editor_review->get_error_code(), 'Branch author cannot self-approve selected conflicts' );
	wp_set_current_user( (int) $reviewer_id );
	wbfp_check( true === $workflow->decide( $reviewed_branch, true, 'The selected fields are approved.' ), 'Separate editor explicitly approves conflict choices' );
	wp_set_current_user( $admin_id );
	wbfp_check( $workflow->is_approved( $reviewed_branch ), 'Resolution approval remains tied to content and choices' );
	$missing_choice_merge = $merges->merge( $reviewed_branch, false );
	wbfp_check( is_wp_error( $missing_choice_merge ) && 'wbfp_approved_resolutions_mismatch' === $missing_choice_merge->get_error_code(), 'Approved conflict cannot merge without approved selections' );
	$wrong_choice_merge = $merges->merge(
		$reviewed_branch,
		false,
		array(
			'post.post_title'   => 'original',
			'post.post_excerpt' => 'branch',
		)
	);
	wbfp_check( is_wp_error( $wrong_choice_merge ) && 'wbfp_approved_resolutions_mismatch' === $wrong_choice_merge->get_error_code(), 'Approved conflict rejects alternate selections' );
	update_post_meta(
		$reviewed_branch,
		\WP_Branches_For_Post\Workflow_Service::META_RESOLUTION_PROPOSAL,
		array(
			'post.post_title'   => 'original',
			'post.post_excerpt' => 'branch',
		)
	);
	wbfp_check( ! $workflow->is_approved( $reviewed_branch ), 'Modifying the stored proposal invalidates its approved hash' );
	update_post_meta( $reviewed_branch, \WP_Branches_For_Post\Workflow_Service::META_RESOLUTION_PROPOSAL, $reviewed_choices );
	wbfp_check( $workflow->is_approved( $reviewed_branch ), 'Restoring identical approved choices preserves exact approval' );
	$selective_approved_merge = $merges->merge( $reviewed_branch, false, $reviewed_choices );
	wbfp_check( $reviewed_original === $selective_approved_merge, 'Approved selective conflict merge succeeds with unchanged choices' );
	wbfp_check( 'Reviewed branch title' === get_post( $reviewed_original )->post_title && 'Reviewed original excerpt' === get_post( $reviewed_original )->post_excerpt, 'Reviewed conflict choices select correct sides' );
	wbfp_check( ! metadata_exists( 'post', $reviewed_original, \WP_Branches_For_Post\Workflow_Service::META_RESOLUTION_PROPOSAL ), 'Resolution proposals never leak into the published original' );

	$stale_review_original = wbfp_make_post();
	$stale_review_branch   = $branches->create( $stale_review_original );
	wbfp_check( ! is_wp_error( $stale_review_branch ), 'Create stale-proposal candidate' );
	$stale_review_branch = (int) $stale_review_branch;
	$created_posts[]     = $stale_review_branch;
	wp_update_post(
		array(
			'ID'         => $stale_review_original,
			'post_title' => 'Original conflict value',
		)
	);
	wp_update_post(
		array(
			'ID'         => $stale_review_branch,
			'post_title' => 'Branch conflict value',
		)
	);
	wbfp_check( true === $workflow->request_review( $stale_review_branch, array( 'post.post_title' => 'branch' ) ), 'Propose current conflict choice for independent review' );
	wp_update_post(
		array(
			'ID'         => $stale_review_original,
			'post_title' => 'Original changed after proposal',
		)
	);
	wp_set_current_user( (int) $reviewer_id );
	$stale_choice_review = $workflow->decide( $stale_review_branch, true );
	wbfp_check( is_wp_error( $stale_choice_review ) && 'wbfp_review_state_changed' === $stale_choice_review->get_error_code(), 'Reviewer rejects stale proposals after concurrent original edits' );
	wp_set_current_user( $admin_id );

	// Scheduled merge: expire safely on competing edits, and execute a fresh approved job.
	$scheduled_original = wbfp_make_post();
	$scheduled_branch   = $branches->create( $scheduled_original );
	wbfp_check( ! is_wp_error( $scheduled_branch ), 'Create scheduling candidate' );
	$scheduled_branch = (int) $scheduled_branch;
	$created_posts[]  = $scheduled_branch;
	wp_update_post(
		array(
			'ID'           => $scheduled_branch,
			'post_content' => 'Scheduled branch proposal',
		)
	);
	wbfp_check( true === $workflow->request_review( $scheduled_branch ), 'Request review for scheduled proposal' );
	$workflow_rest_request = new WP_REST_Request( 'GET', '/wbfp/v1/branches/' . $scheduled_branch . '/workflow' );
	$workflow_rest_request->set_param( 'id', $scheduled_branch );
	$workflow_status = $workflow->rest_status( $workflow_rest_request )->get_data();
	wbfp_check( 'pending' === $workflow_status['state'] && $workflow_status['requires_approval'] && ! $workflow_status['is_approved'], 'Workflow REST status exposes pending approval safely' );
	wbfp_check( 'Pending review' === $workflow_status['state_label'], 'Workflow REST status exposes a readable review status' );
	wbfp_check( '' === $workflow_status['schedule_error_message'], 'Workflow REST status has no schedule error message without an error' );
	wbfp_check( wp_timezone_string() === $workflow_status['site_timezone'], 'Workflow REST status includes authoritative site timezone for editor scheduling' );
	wbfp_check( ! isset( $workflow_status['review_token'] ) && ! isset( $workflow_status['schedule_state_token'] ), 'Workflow REST status does not expose internal fingerprints' );
	wp_set_current_user( (int) $reviewer_id );
	wbfp_check( true === $workflow->decide( $scheduled_branch, true ), 'Independent reviewer approves scheduled proposal' );
	wp_set_current_user( $admin_id );
	wbfp_check( true === $workflow->schedule( $scheduled_branch, time() + HOUR_IN_SECONDS ), 'Approved branch can schedule a future merge' );
	wbfp_check( wp_next_scheduled( \WP_Branches_For_Post\Workflow_Service::CRON_HOOK, array( $scheduled_branch, (string) get_post_meta( $scheduled_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_EVENT_ID, true ) ) ) > 0, 'One-time WordPress cron event was registered' );
	$scheduled_event = (string) get_post_meta( $scheduled_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_EVENT_ID, true );
	$workflow->execute_schedule( $scheduled_branch, 'obsolete-event' );
	wbfp_check( 'draft' === get_post_status( $scheduled_branch ), 'Obsolete cron callbacks cannot publish a branch' );
	$workflow->execute_schedule( $scheduled_branch, $scheduled_event );
	wbfp_check( 'draft' === get_post_status( $scheduled_branch ), 'Manual invocation before scheduled time never publishes early' );
	wp_update_post(
		array(
			'ID'         => $scheduled_original,
			'post_title' => 'Public changed before schedule',
		)
	);
	update_post_meta( $scheduled_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_AT, gmdate( 'Y-m-d H:i:s', time() - 1 ) );
	$workflow->execute_schedule( $scheduled_branch, (string) get_post_meta( $scheduled_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_EVENT_ID, true ) );
	wbfp_check( 'draft' === get_post_status( $scheduled_branch ) && 'wbfp_schedule_stale' === get_post_meta( $scheduled_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_ERROR, true ), 'Stale cron refuses to merge and records its failure' );
	wbfp_check( 'Original content' === get_post( $scheduled_original )->post_content, 'Failed schedule preserves public content' );
	$failed_request = new WP_REST_Request( 'GET', '/wbfp/v1/branches/' . $scheduled_branch . '/workflow' );
	$failed_request->set_param( 'id', $scheduled_branch );
	$failed_status = $workflow->rest_status( $failed_request )->get_data();
	wbfp_check( 'wbfp_schedule_stale' === $failed_status['schedule_error'] && str_contains( $failed_status['schedule_error_message'], 'content changed' ), 'A failed schedule is explained in words, with the code kept for integrations' );

	$fresh_original = wbfp_make_post();
	$fresh_branch   = $branches->create( $fresh_original );
	wbfp_check( ! is_wp_error( $fresh_branch ), 'Create fresh scheduled merge candidate' );
	$fresh_branch    = (int) $fresh_branch;
	$created_posts[] = $fresh_branch;
	wp_update_post(
		array(
			'ID'           => $fresh_branch,
			'post_content' => 'Approved cron merge content',
		)
	);
	wbfp_check( true === $workflow->request_review( $fresh_branch ), 'Request review for fresh cron candidate' );
	wp_set_current_user( (int) $reviewer_id );
	wbfp_check( true === $workflow->decide( $fresh_branch, true ), 'Approve fresh cron candidate' );
	wp_set_current_user( $admin_id );
	wbfp_check( true === $workflow->schedule( $fresh_branch, time() + HOUR_IN_SECONDS ), 'Schedule unmodified approved content' );
	update_post_meta( $fresh_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_AT, gmdate( 'Y-m-d H:i:s', time() - 1 ) );
	$workflow->execute_schedule( $fresh_branch, (string) get_post_meta( $fresh_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_EVENT_ID, true ) );
	wbfp_check( 'trash' === get_post_status( $fresh_branch ) && 'Approved cron merge content' === get_post( $fresh_original )->post_content, 'Authorized cron execution merges the approved snapshot' );
	$reject_original = wbfp_make_post();
	$reject_branch   = $branches->create( $reject_original );
	wbfp_check( ! is_wp_error( $reject_branch ), 'Create branch for changes-requested hook test' );
	$reject_branch   = (int) $reject_branch;
	$created_posts[] = $reject_branch;
	wp_update_post(
		array(
			'ID'           => $reject_branch,
			'post_content' => 'Draft needing revision',
		)
	);
	wbfp_check( true === $workflow->request_review( $reject_branch ), 'Request review before requesting changes' );
	wp_set_current_user( (int) $reviewer_id );
	wbfp_check( true === $workflow->decide( $reject_branch, false, 'Please clarify intro' ), 'Independent reviewer can request changes' );
	wp_set_current_user( $admin_id );
	wbfp_check( ! empty( $workflow_hooks['wbfp_workflow_review_requested'] ), 'Workflow review-requested action hook fires' );
	wbfp_check( ! empty( $workflow_hooks['wbfp_workflow_approved'] ), 'Workflow approved action hook fires' );
	wbfp_check( ! empty( $workflow_hooks['wbfp_workflow_changes_requested'] ), 'Workflow changes-requested action hook fires' );
	wbfp_check( ! empty( $workflow_hooks['wbfp_workflow_scheduled'] ), 'Workflow scheduled action hook fires' );
	wbfp_check( ! empty( $workflow_hooks['wbfp_scheduled_merge_failed'] ), 'Scheduled merge failure action hook fires' );
	foreach ( $hook_recorders as $hook_name => $hook_cb ) {
		remove_action( $hook_name, $hook_cb, 10 );
	}
	remove_filter( 'wbfp_require_approval', $require_approval, 10 );
	// Non-approval sites should still reject empty scheduled merges.
	$empty_original = wbfp_make_post();
	$empty_branch   = $branches->create( $empty_original );
	wbfp_check( ! is_wp_error( $empty_branch ), 'Create an untouched branch for schedule guard test' );
	$empty_branch    = (int) $empty_branch;
	$created_posts[] = $empty_branch;
	$empty_schedule  = $workflow->schedule( $empty_branch, time() + HOUR_IN_SECONDS );
	wbfp_check( is_wp_error( $empty_schedule ) && 'wbfp_schedule_no_changes' === $empty_schedule->get_error_code(), 'Empty branch cannot be scheduled' );

	$discard_original = wbfp_make_post();
	$discard_branch   = $branches->create( $discard_original );
	wbfp_check( ! is_wp_error( $discard_branch ), 'Create branch for scheduled discard cleanup' );
	$discard_branch  = (int) $discard_branch;
	$created_posts[] = $discard_branch;
	wp_update_post(
		array(
			'ID'           => $discard_branch,
			'post_content' => 'Change scheduled to be discarded',
		)
	);
	wbfp_check( true === $workflow->schedule( $discard_branch, time() + HOUR_IN_SECONDS ), 'Schedule branch before discarding it' );
	$discard_event_id = (string) get_post_meta( $discard_branch, \WP_Branches_For_Post\Workflow_Service::META_SCHEDULE_EVENT_ID, true );
	wbfp_check( true === $merges->discard( $discard_branch ), 'Discard scheduled branch safely' );
	wbfp_check( false === wp_next_scheduled( \WP_Branches_For_Post\Workflow_Service::CRON_HOOK, array( $discard_branch, $discard_event_id ) ), 'Discard cancels its pending cron event' );


	// Backslashes must survive the metadata round trip (post meta is unslashed on save).
	$slash_content  = '<!-- wp:paragraph {"className":"a\u0026b"} --><p class="a&amp;b">C:\Users\demo \\ done</p><!-- /wp:paragraph -->';
	$slash_original = wbfp_make_post( wp_slash( array( 'post_content' => $slash_content ) ) );
	wbfp_check( get_post( $slash_original )->post_content === $slash_content, 'Fixture content with backslashes is stored verbatim' );
	$slash_branch = $branches->create( $slash_original );
	wbfp_check( ! is_wp_error( $slash_branch ), 'Create a branch for content containing backslashes' );
	$slash_branch    = (int) $slash_branch;
	$created_posts[] = $slash_branch;
	wbfp_check( get_post( $slash_branch )->post_content === $slash_content, 'Branch content keeps every backslash' );
	wbfp_check( $slash_content === $branches->get_base_snapshot( $slash_branch )['merge']['post']['post_content'], 'Stored baseline snapshot keeps every backslash' );
	wp_update_post(
		wp_slash(
			array(
				'ID'         => $slash_original,
				'post_title' => 'Newer original title \ kept',
			)
		)
	);
	wbfp_check( ! is_wp_error( $branches->rebase( $slash_branch ) ), 'Rebase a branch whose content contains backslashes' );
	$slash_edited = str_replace( 'done', 'edited \n literal', $slash_content );
	wp_update_post(
		wp_slash(
			array(
				'ID'           => $slash_branch,
				'post_content' => $slash_edited,
			)
		)
	);
	wbfp_check( ! is_wp_error( $merges->merge( $slash_branch ) ), 'Merge a branch whose content contains backslashes' );
	wbfp_check( get_post( $slash_original )->post_content === $slash_edited, 'Merged original keeps every backslash' );

	echo "\nREAL WordPress RESULT: {$GLOBALS['wbfp_checks']} / {$GLOBALS['wbfp_checks']} checks passed.\n";
} finally {
	wp_set_current_user( $admin_id );
	foreach ( array_unique( array_map( 'intval', $created_posts ) ) as $post_id ) {
		if ( $post_id > 0 && get_post( $post_id ) ) {
			wp_delete_post( $post_id, true );
		}
	}
	foreach ( $created_terms as $term ) {
		if ( ! empty( $term['term_id'] ) && ! empty( $term['taxonomy'] ) ) {
			wp_delete_term( (int) $term['term_id'], (string) $term['taxonomy'] );
		}
	}
	foreach ( array_reverse( $created_taxonomies ) as $taxonomy ) {
		if ( taxonomy_exists( $taxonomy ) ) {
			unregister_taxonomy( $taxonomy );
		}
	}
	foreach ( array_unique( array_map( 'intval', $created_users ) ) as $user_id ) {
		if ( $user_id > 0 && get_userdata( $user_id ) ) {
			wp_delete_user( $user_id );
		}
	}
}
