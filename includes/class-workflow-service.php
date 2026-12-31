<?php
/**
 * Optional team approval and fail-closed scheduled branch merges.
 *
 * @package WPBranchesForPost
 */

namespace WP_Branches_For_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Workflow metadata is kept on the working draft, never on the public original.
 */
final class Workflow_Service {
	public const META_STATE                    = '_wbfp_workflow_state';
	public const META_REQUEST_BY               = '_wbfp_review_requested_by';
	public const META_REQUEST_TOKEN            = '_wbfp_review_requested_state_token';
	public const META_REVIEW_BY                = '_wbfp_reviewed_by';
	public const META_REVIEWED_AT              = '_wbfp_reviewed_at_gmt';
	public const META_REQUESTED_AT             = '_wbfp_review_requested_at_gmt';
	public const META_REVIEW_TOKEN             = '_wbfp_approved_state_token';
	public const META_REVIEW_NOTE              = '_wbfp_review_feedback';
	public const META_RESOLUTION_PROPOSAL      = '_wbfp_resolution_proposal';
	public const META_APPROVED_RESOLUTION_HASH = '_wbfp_approved_resolution_hash';
	public const META_SCHEDULE_AT              = '_wbfp_schedule_at_gmt';
	public const META_SCHEDULE_BY              = '_wbfp_schedule_by';
	public const META_SCHEDULE_TOKEN           = '_wbfp_schedule_state_token';
	public const META_SCHEDULE_EVENT_ID        = '_wbfp_schedule_event_id';
	public const META_SCHEDULE_ERROR           = '_wbfp_schedule_error';
	public const CRON_HOOK                     = 'wbfp_run_scheduled_merge';

	/**
	 * Branch relationship service.
	 *
	 * @var Branch_Service
	 */
	private Branch_Service $branches;

	/**
	 * Reviewed merge executor.
	 *
	 * @var Merge_Service
	 */
	private Merge_Service $merges;

	/**
	 * Initialize editorial workflow services.
	 *
	 * @param Branch_Service $branches Branch relationship and analysis service.
	 * @param Merge_Service  $merges   Service that executes reviewed merges.
	 */
	public function __construct( Branch_Service $branches, Merge_Service $merges ) {
		$this->branches = $branches;
		$this->merges   = $merges;
	}

	/**
	 * Register the workflow screen, REST routes, cron handler and list shortcuts.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( self::CRON_HOOK, array( $this, 'execute_schedule' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_post_wbfp_workflow', array( $this, 'admin_action' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'wbfp_after_merge', array( $this, 'on_branch_merged' ), 10, 1 );
		add_action( 'wbfp_after_discard', array( $this, 'on_branch_merged' ), 10, 1 );
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 20, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_action' ), 20, 2 );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar' ), 100 );
	}

	/**
	 * Determine whether a branch needs independent approval before it can be merged.
	 *
	 * The site-wide "wbfp_require_approval" option is the default; the filter of the
	 * same name lets extensions apply a different policy per branch.
	 *
	 * @param int $branch_id   Branch post ID.
	 * @param int $original_id Original post ID.
	 * @return bool
	 */
	public static function requires_approval( int $branch_id, int $original_id ): bool {
		return (bool) apply_filters( 'wbfp_require_approval', (bool) get_option( 'wbfp_require_approval', false ), $branch_id, $original_id );
	}

	/**
	 * Build a fingerprint of everything a reviewer or scheduler looked at.
	 *
	 * The token changes when the branch, the original, the baseline or the
	 * relationship between them changes, which invalidates approvals and schedules.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return string SHA-256 token, or an empty string when the state cannot be verified.
	 */
	public function state_token( int $branch_id ): string {
		if ( ! $this->branches->is_branch( $branch_id ) || ! get_post( $branch_id ) ) {
			return '';
		}
		$original_id = $this->branches->get_original_id( $branch_id );
		$original    = get_post( $original_id );
		$branch      = get_post( $branch_id );
		$base        = get_post_meta( $branch_id, Branch_Service::META_BASE_SNAPSHOT, true );
		if ( ! $original || ! $branch || ! is_array( $base ) ) {
			return '';
		}
		$payload = array(
			'original_id' => $original_id,
			'base'        => Sync_Service::state_hash_from_payload( $base ),
			'original'    => Sync_Service::state_hash( $original_id ),
			'branch'      => Sync_Service::state_hash( $branch_id ),
		);
		if ( in_array( '', array( $payload['base'], $payload['original'], $payload['branch'] ), true ) ) {
			return '';
		}
		return hash( 'sha256', wp_json_encode( $payload ) );
	}

	/**
	 * Determine whether a branch holds an approval that is still valid right now.
	 *
	 * A stored "approved" flag is not enough: the content fingerprint and any conflict
	 * choices must match what was approved, and the reviewer must still be allowed to
	 * approve this post.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return bool
	 */
	public function is_approved( int $branch_id ): bool {
		$stored            = (string) get_post_meta( $branch_id, self::META_REVIEW_TOKEN, true );
		$now               = $this->state_token( $branch_id );
		$reviewer          = (int) get_post_meta( $branch_id, self::META_REVIEW_BY, true );
		$creator           = (int) get_post_meta( $branch_id, Branch_Service::META_CREATOR_USER_ID, true );
		$requester         = (int) get_post_meta( $branch_id, self::META_REQUEST_BY, true );
		$original          = get_post( $this->branches->get_original_id( $branch_id ) );
		$type              = $original ? get_post_type_object( $original->post_type ) : null;
		$proposal          = $this->resolution_proposal( $branch_id );
		$analysis          = $this->branches->analyze_branch( $branch_id );
		$approved_choices  = (string) get_post_meta( $branch_id, self::META_APPROVED_RESOLUTION_HASH, true );
		$proposal_hash     = $proposal ? hash( 'sha256', wp_json_encode( $proposal ) ) : '';
		$resolutions_valid = $this->valid_resolution_proposal( $analysis, $proposal );
		if ( 'conflict' === ( $analysis['state'] ?? '' ) ) {
			$resolutions_valid = $resolutions_valid && '' !== $proposal_hash
				&& '' !== $approved_choices && hash_equals( $approved_choices, $proposal_hash );
		} else {
			$resolutions_valid = $resolutions_valid && '' === $approved_choices;
		}
		return $resolutions_valid && 'approved' === get_post_meta( $branch_id, self::META_STATE, true )
			&& $reviewer > 0 && $creator > 0 && $reviewer !== $creator && $reviewer !== $requester
			&& $original && $type && ! empty( $type->cap->edit_others_posts )
			&& user_can( $reviewer, $type->cap->edit_others_posts )
			&& user_can( $reviewer, 'edit_post', $original->ID )
			&& user_can( $reviewer, 'edit_post', $branch_id )
			&& '' !== $stored && '' !== $now && hash_equals( $stored, $now );
	}

	/**
	 * Enforce the approval policy so that a direct merge can never bypass it.
	 *
	 * @param int                  $branch_id   Branch post ID.
	 * @param int                  $original_id Original post ID.
	 * @param array<string,string> $resolutions Conflict choices submitted with the merge.
	 * @return \WP_Error|null Error when the merge must be blocked, otherwise null.
	 */
	public function merge_gate( int $branch_id, int $original_id, array $resolutions = array() ): ?\WP_Error {
		if ( ! self::requires_approval( $branch_id, $original_id ) ) {
			return null;
		}
		if ( ! $this->is_approved( $branch_id ) ) {
			return new \WP_Error( 'wbfp_approval_required', __( 'This branch needs approval for its current contents before it can be merged.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$approved = $this->resolution_proposal( $branch_id );
		if ( $approved !== $resolutions ) {
			return new \WP_Error( 'wbfp_approved_resolutions_mismatch', __( 'Review the currently approved conflict choices before merging.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * Only someone with independent editorial authority can approve: neither the
	 * branch creator nor the person who requested this review.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return bool
	 */
	public function can_review( int $branch_id ): bool {
		$original_id = $this->branches->get_original_id( $branch_id );
		$post        = get_post( $original_id );
		$type        = $post ? get_post_type_object( $post->post_type ) : null;
		$creator     = (int) get_post_meta( $branch_id, Branch_Service::META_CREATOR_USER_ID, true );
		$requester   = (int) get_post_meta( $branch_id, self::META_REQUEST_BY, true );
		return $post && $type && $creator > 0 && get_current_user_id() > 0
			&& ! in_array( get_current_user_id(), array( $creator, $requester ), true )
			&& current_user_can( 'edit_post', $branch_id )
			&& current_user_can( 'edit_post', $original_id )
			&& ! empty( $type->cap->edit_others_posts )
			&& current_user_can( $type->cap->edit_others_posts );
	}

	/**
	 * Submit the current state of a branch for review.
	 *
	 * Any earlier approval and pending schedule are discarded.
	 *
	 * @param int                  $branch_id   Branch post ID.
	 * @param array<string,string> $resolutions Proposed choice for every conflicting field.
	 * @return true|\WP_Error
	 */
	public function request_review( int $branch_id, array $resolutions = array() ) {
		if ( ! $this->can_edit( $branch_id ) ) {
			return new \WP_Error( 'wbfp_review_denied', __( 'You cannot request review for this branch.', 'wp-branches-for-post' ), array( 'status' => 403 ) );
		}
		$token = $this->state_token( $branch_id );
		if ( '' === $token ) {
			return new \WP_Error( 'wbfp_review_unavailable', __( 'This branch cannot be reviewed until its baseline is valid.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$analysis = $this->branches->analyze_branch( $branch_id );
		if ( empty( $analysis['analysis']['branch_changes'] ) ) {
			return new \WP_Error(
				'wbfp_review_no_changes',
				__( 'No mergeable branch changes are currently detected.', 'wp-branches-for-post' ),
				array( 'status' => 409 )
			);
		}
		if ( ! $this->valid_resolution_proposal( $analysis, $resolutions ) ) {
			return new \WP_Error( 'wbfp_review_resolution_invalid', __( 'Choose an original or branch value for every supported conflict before requesting review.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$this->cancel_event( $branch_id );
		delete_post_meta( $branch_id, self::META_REVIEW_TOKEN );
		delete_post_meta( $branch_id, self::META_APPROVED_RESOLUTION_HASH );
		if ( $resolutions ) {
			update_post_meta( $branch_id, self::META_RESOLUTION_PROPOSAL, $resolutions );
		} else {
			delete_post_meta( $branch_id, self::META_RESOLUTION_PROPOSAL );
		}
		update_post_meta( $branch_id, self::META_STATE, 'pending' );
		update_post_meta( $branch_id, self::META_REQUEST_BY, get_current_user_id() );
		update_post_meta( $branch_id, self::META_REQUESTED_AT, current_time( 'mysql', true ) );
		update_post_meta( $branch_id, self::META_REQUEST_TOKEN, $token );
		update_post_meta( $branch_id, self::META_REVIEW_NOTE, '' );

		/**
		 * Fires after a branch is submitted for editorial review.
		 *
		 * @param int                  $branch_id   Branch post ID.
		 * @param int                  $original_id Original post ID.
		 * @param int                  $user_id     User ID who requested review.
		 * @param array<string,string> $resolutions Proposed conflict resolutions, if any.
		 */
		do_action( 'wbfp_workflow_review_requested', $branch_id, $this->branches->get_original_id( $branch_id ), get_current_user_id(), $resolutions );
		return true;
	}

	/**
	 * Approve or reject the exact state that was submitted for review.
	 *
	 * @param int    $branch_id Branch post ID.
	 * @param bool   $approve   True to approve, false to request changes.
	 * @param string $note      Optional feedback, truncated to 2000 characters.
	 * @return true|\WP_Error
	 */
	public function decide( int $branch_id, bool $approve, string $note = '' ) {
		if ( ! $this->can_review( $branch_id ) ) {
			return new \WP_Error( 'wbfp_review_denied', __( 'An independent authorized editor must review this branch.', 'wp-branches-for-post' ), array( 'status' => 403 ) );
		}
		if ( 'pending' !== get_post_meta( $branch_id, self::META_STATE, true ) ) {
			return new \WP_Error( 'wbfp_review_not_pending', __( 'This branch has not been submitted for review.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$token = $this->state_token( $branch_id );
		if ( '' === $token ) {
			return new \WP_Error( 'wbfp_review_unavailable', __( 'The branch review state could not be verified.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$requested = (string) get_post_meta( $branch_id, self::META_REQUEST_TOKEN, true );
		if ( '' === $requested || ! hash_equals( $requested, $token ) ) {
			return new \WP_Error( 'wbfp_review_state_changed', __( 'The branch changed after review was requested. Submit it for review again.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		if ( $approve ) {
			$analysis   = $this->branches->analyze_branch( $branch_id );
			$proposal   = $this->resolution_proposal( $branch_id );
			$approvable = in_array( $analysis['state'] ?? '', array( Branch_Service::CONFLICT_CLEAN, Branch_Service::CONFLICT_REBASE, Branch_Service::CONFLICT_INFORMATIONAL, Branch_Service::CONFLICT_CONFLICT ), true );
			if ( ! $approvable || ! $this->valid_resolution_proposal( $analysis, $proposal ) ) {
				return new \WP_Error( 'wbfp_review_conflicts', __( 'Resolve conflicting or unknown branch changes before approval.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
			}
			update_post_meta( $branch_id, self::META_REVIEW_TOKEN, $token );
			if ( $proposal ) {
				update_post_meta( $branch_id, self::META_APPROVED_RESOLUTION_HASH, hash( 'sha256', wp_json_encode( $proposal ) ) );
			} else {
				delete_post_meta( $branch_id, self::META_APPROVED_RESOLUTION_HASH );
			}
		} else {
			delete_post_meta( $branch_id, self::META_REVIEW_TOKEN );
			delete_post_meta( $branch_id, self::META_APPROVED_RESOLUTION_HASH );
			$this->cancel_event( $branch_id );
		}
		$sanitized_note = wp_html_excerpt( sanitize_textarea_field( $note ), 2000, '' );
		update_post_meta( $branch_id, self::META_STATE, $approve ? 'approved' : 'rejected' );
		update_post_meta( $branch_id, self::META_REVIEW_BY, get_current_user_id() );
		update_post_meta( $branch_id, self::META_REVIEWED_AT, current_time( 'mysql', true ) );
		update_post_meta( $branch_id, self::META_REVIEW_NOTE, wp_slash( $sanitized_note ) );

		$original_id = $this->branches->get_original_id( $branch_id );
		$reviewer_id = get_current_user_id();
		if ( $approve ) {
			/**
			 * Fires after an editorial reviewer approves a branch.
			 *
			 * @param int    $branch_id   Branch post ID.
			 * @param int    $original_id Original post ID.
			 * @param int    $reviewer_id Reviewer user ID.
			 * @param string $note        Optional review feedback.
			 */
			do_action( 'wbfp_workflow_approved', $branch_id, $original_id, $reviewer_id, $sanitized_note );
		} else {
			/**
			 * Fires after an editorial reviewer requests changes on a branch.
			 *
			 * @param int    $branch_id   Branch post ID.
			 * @param int    $original_id Original post ID.
			 * @param int    $reviewer_id Reviewer user ID.
			 * @param string $note        Optional review feedback.
			 */
			do_action( 'wbfp_workflow_changes_requested', $branch_id, $original_id, $reviewer_id, $sanitized_note );
		}
		return true;
	}

	/**
	 * Current proposed choices, never public content or arbitrary metadata.
	 *
	 * @param int $branch_id Branch ID.
	 * @return array<string,string>
	 */
	public function resolution_proposal( int $branch_id ): array {
		$stored = get_post_meta( $branch_id, self::META_RESOLUTION_PROPOSAL, true );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Check that conflict choices fit the current analysis.
	 *
	 * A conflicted branch needs a choice for exactly the conflicting, allowlisted
	 * fields. A branch without conflicts must not carry any choices.
	 *
	 * @param array<string,mixed>  $analysis    Current branch analysis.
	 * @param array<string,string> $resolutions Proposed choices.
	 * @return bool
	 */
	private function valid_resolution_proposal( array $analysis, array $resolutions ): bool {
		if ( Branch_Service::CONFLICT_CONFLICT !== ( $analysis['state'] ?? '' ) ) {
			return empty( $resolutions );
		}
		if ( ! $resolutions || empty( $analysis['base'] ) || empty( $analysis['original'] ) || empty( $analysis['branch'] ) ) {
			return false;
		}
		$target = Sync_Service::merged_snapshot( $analysis['base'], $analysis['original'], $analysis['branch'], false, $resolutions );
		return ! is_wp_error( $target );
	}

	/**
	 * Schedule a one-time merge through WP-Cron.
	 *
	 * The time is an absolute Unix timestamp; the branch post status is not used. The
	 * original stays published and unchanged until the cron merge runs.
	 *
	 * @param int $branch_id Branch post ID.
	 * @param int $timestamp When to merge, between one minute and one year from now.
	 * @return true|\WP_Error
	 */
	public function schedule( int $branch_id, int $timestamp ) {
		if ( ! $this->can_edit( $branch_id ) ) {
			return new \WP_Error( 'wbfp_schedule_denied', __( 'You cannot schedule a merge for this branch.', 'wp-branches-for-post' ), array( 'status' => 403 ) );
		}
		if ( $timestamp < time() + 60 || $timestamp > time() + YEAR_IN_SECONDS ) {
			return new \WP_Error( 'wbfp_schedule_invalid', __( 'Choose a future time within the next year.', 'wp-branches-for-post' ), array( 'status' => 400 ) );
		}
		$original_id = $this->branches->get_original_id( $branch_id );
		$gate        = $this->merge_gate( $branch_id, $original_id );
		if ( $gate ) {
			return $gate;
		}
		$analysis = $this->branches->analyze_branch( $branch_id );
		if ( ! in_array( $analysis['state'] ?? '', array( Branch_Service::CONFLICT_CLEAN, Branch_Service::CONFLICT_REBASE, Branch_Service::CONFLICT_INFORMATIONAL ), true ) ) {
			return new \WP_Error( 'wbfp_schedule_conflict', __( 'Review and resolve conflicts before scheduling a merge.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		if ( empty( $analysis['analysis']['branch_changes'] ) ) {
			return new \WP_Error( 'wbfp_schedule_no_changes', __( 'Make changes to the branch before scheduling a merge.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$token = $this->state_token( $branch_id );
		if ( '' === $token ) {
			return new \WP_Error( 'wbfp_schedule_invalid_state', __( 'The current content state could not be verified.', 'wp-branches-for-post' ), array( 'status' => 409 ) );
		}
		$this->cancel_event( $branch_id );
		$event_id = wp_generate_uuid4();
		$result   = wp_schedule_single_event( $timestamp, self::CRON_HOOK, array( $branch_id, $event_id ), true );
		if ( is_wp_error( $result ) || ! $result ) {
			return new \WP_Error( 'wbfp_schedule_failed', __( 'WordPress could not schedule the merge.', 'wp-branches-for-post' ), array( 'status' => 500 ) );
		}
		update_post_meta( $branch_id, self::META_SCHEDULE_AT, gmdate( 'Y-m-d H:i:s', $timestamp ) );
		update_post_meta( $branch_id, self::META_SCHEDULE_BY, get_current_user_id() );
		update_post_meta( $branch_id, self::META_SCHEDULE_TOKEN, $token );
		update_post_meta( $branch_id, self::META_SCHEDULE_EVENT_ID, $event_id );
		delete_post_meta( $branch_id, self::META_SCHEDULE_ERROR );

		/**
		 * Fires after a branch merge is scheduled through WP-Cron.
		 *
		 * @param int $branch_id   Branch post ID.
		 * @param int $original_id Original post ID.
		 * @param int $timestamp   Scheduled Unix timestamp (UTC).
		 * @param int $user_id     User ID who scheduled the merge.
		 */
		do_action( 'wbfp_workflow_scheduled', $branch_id, $original_id, $timestamp, get_current_user_id() );
		return true;
	}

	/**
	 * Cancel the pending scheduled merge of a branch.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return true|\WP_Error
	 */
	public function cancel( int $branch_id ) {
		if ( ! $this->can_edit( $branch_id ) ) {
			return new \WP_Error( 'wbfp_schedule_denied', __( 'You cannot cancel this scheduled merge.', 'wp-branches-for-post' ), array( 'status' => 403 ) );
		}
		$this->cancel_event( $branch_id );
		return true;
	}

	/**
	 * Run a scheduled merge once it is due.
	 *
	 * The merge runs as the user who scheduled it, so their current permissions and
	 * the approval policy still apply, and conflicts are never forced. The random
	 * event ID stops a stale cron callback from executing a newer schedule.
	 *
	 * @param int    $branch_id Branch post ID.
	 * @param string $event_id  Unique ID passed through the cron event.
	 * @return void
	 */
	public function execute_schedule( int $branch_id, string $event_id = '' ): void {
		$expected_event = (string) get_post_meta( $branch_id, self::META_SCHEDULE_EVENT_ID, true );
		if ( '' === $event_id || '' === $expected_event || ! hash_equals( $expected_event, $event_id ) ) {
			return;
		}
		$actor = (int) get_post_meta( $branch_id, self::META_SCHEDULE_BY, true );
		$token = (string) get_post_meta( $branch_id, self::META_SCHEDULE_TOKEN, true );
		$time  = (string) get_post_meta( $branch_id, self::META_SCHEDULE_AT, true );
		$prior = get_current_user_id();
		wp_set_current_user( $actor );
		try {
			$now = $this->state_token( $branch_id );
			$due = '' !== $time ? strtotime( $time . ' UTC' ) : false;
			if ( ! $actor || '' === $token || '' === $now || ! hash_equals( $token, $now ) ) {
				$error = 'wbfp_schedule_stale';
			} elseif ( false === $due || $due > time() ) {
				// An old or manually invoked callback must not publish early.
				return;
			} elseif ( ! $this->can_edit( $branch_id ) ) {
				$error = 'wbfp_schedule_permission_changed';
			} else {
				$original_id = $this->branches->get_original_id( $branch_id );
				$gate        = $this->merge_gate( $branch_id, $original_id );
				$result      = $gate ? $gate : $this->merges->merge( $branch_id, false );
				$error       = is_wp_error( $result ) ? $result->get_error_code() : '';
			}
			if ( '' !== $error ) {
				update_post_meta( $branch_id, self::META_SCHEDULE_ERROR, $error );
			}
			// Only completed/failed jobs clear their scheduled state.
			$this->cancel_event( $branch_id );
			if ( '' !== $error ) {
				/**
				 * Fires when a scheduled branch merge fails closed without merging.
				 *
				 * @param int    $branch_id   Branch post ID.
				 * @param int    $original_id Original post ID.
				 * @param string $error       Machine-readable error code.
				 * @param int    $actor       User ID who scheduled the merge.
				 */
				do_action( 'wbfp_scheduled_merge_failed', $branch_id, $this->branches->get_original_id( $branch_id ), $error, $actor );
			}
		} finally {
			wp_set_current_user( $prior );
		}
	}

	/**
	 * Clear a pending schedule after a branch is merged or discarded.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return void
	 */
	public function on_branch_merged( int $branch_id ): void {
		$this->cancel_event( $branch_id );
	}

	/**
	 * Determine whether the current user may manage the workflow of a branch.
	 *
	 * Requires an active draft branch, a usable original of the same post type, and
	 * edit permission on both posts.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return bool
	 */
	private function can_edit( int $branch_id ): bool {
		$original_id = $this->branches->get_original_id( $branch_id );
		$branch      = get_post( $branch_id );
		$original    = get_post( $original_id );
		return $this->branches->is_branch( $branch_id )
			&& $branch && $original && 'draft' === $branch->post_status
			&& ! in_array( $original->post_status, array( 'trash', 'auto-draft' ), true )
			&& $branch->post_type === $original->post_type
			&& current_user_can( 'edit_post', $branch_id ) && current_user_can( 'edit_post', $original_id );
	}

	/**
	 * Delete the metadata describing a pending schedule.
	 *
	 * The last schedule error is kept so it can still be shown to editors.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return void
	 */
	private function clear_schedule_meta( int $branch_id ): void {
		delete_post_meta( $branch_id, self::META_SCHEDULE_AT );
		delete_post_meta( $branch_id, self::META_SCHEDULE_BY );
		delete_post_meta( $branch_id, self::META_SCHEDULE_TOKEN );
		delete_post_meta( $branch_id, self::META_SCHEDULE_EVENT_ID );
	}

	/**
	 * Remove the queued cron event of a branch together with its metadata.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return void
	 */
	private function cancel_event( int $branch_id ): void {
		$event_id = (string) get_post_meta( $branch_id, self::META_SCHEDULE_EVENT_ID, true );
		if ( '' !== $event_id ) {
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $branch_id, $event_id ) );
		} else {
			// Clean up any pre-release single-argument event when upgrading.
			wp_clear_scheduled_hook( self::CRON_HOOK, array( $branch_id ) );
		}
		$this->clear_schedule_meta( $branch_id );
	}

	/**
	 * Add a "Review / schedule" link to branch rows in post list tables.
	 *
	 * @param array<string,string> $actions Existing row actions.
	 * @param \WP_Post             $post    Row post.
	 * @return array<string,string>
	 */
	public function row_action( array $actions, \WP_Post $post ): array {
		if ( $this->can_edit( $post->ID ) ) {
			$actions['wbfp_workflow'] = '<a href="' . esc_url( admin_url( 'tools.php?page=wbfp-workflow&branch_id=' . $post->ID ) ) . '">' . esc_html__( 'Review / schedule', 'wp-branches-for-post' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * Add a workflow shortcut to the admin bar while editing a draft branch.
	 *
	 * @param \WP_Admin_Bar $bar WordPress admin bar.
	 * @return void
	 */
	public function admin_bar( \WP_Admin_Bar $bar ): void {
		if ( ! is_admin() || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		global $post;
		if ( ! $screen || 'post' !== $screen->base || ! $post instanceof \WP_Post || ! $this->can_edit( $post->ID ) ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'wbfp-workflow',
				'title' => esc_html__( 'Branch review & schedule', 'wp-branches-for-post' ),
				'href'  => admin_url( 'tools.php?page=wbfp-workflow&branch_id=' . $post->ID ),
			)
		);
	}

	/**
	 * Register the setting that lets site owners require independent approval.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			'wbfp_workflow_settings',
			'wbfp_require_approval',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);
	}

	/**
	 * Register the "Branch Workflow" screen under Tools.
	 *
	 * The menu only needs "read" because the screen filters what each user can see
	 * and checks permissions for every action.
	 *
	 * @return void
	 */
	public function admin_menu(): void {
		add_submenu_page( 'tools.php', __( 'Post Branch Workflow', 'wp-branches-for-post' ), __( 'Branch Workflow', 'wp-branches-for-post' ), 'read', 'wbfp-workflow', array( $this, 'admin_page' ) );
	}

	/**
	 * Render the workflow screen.
	 *
	 * Without a manageable branch in the request it lists pending reviews; with one it
	 * shows that branch's review status, actions and schedule.
	 *
	 * @return void
	 */
	public function admin_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only branch selector; all mutations require a separate POST nonce.
		$branch_id = isset( $_GET['branch_id'] ) ? absint( wp_unslash( $_GET['branch_id'] ) ) : 0;
		if ( ! $branch_id || ! $this->can_edit( $branch_id ) ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Branch Workflow', 'wp-branches-for-post' ) . '</h1><p>' . esc_html__( 'Open an editable working branch and follow its Workflow link to request review or schedule a merge.', 'wp-branches-for-post' ) . '</p>';
			$this->pending_review_queue();
			if ( current_user_can( 'manage_options' ) ) {
				$this->settings_form();
			}
			echo '</div>';
			return;
		}
		$original_id = $this->branches->get_original_id( $branch_id );
		$state       = (string) get_post_meta( $branch_id, self::META_STATE, true );
		$scheduled   = (string) get_post_meta( $branch_id, self::META_SCHEDULE_AT, true );
		$note        = (string) get_post_meta( $branch_id, self::META_REVIEW_NOTE, true );
		$edit_url    = get_edit_post_link( $branch_id, 'raw' );
		echo '<div class="wrap"><h1>' . esc_html__( 'Branch Workflow', 'wp-branches-for-post' ) . '</h1>';
		$this->render_feedback();
		echo '<div class="card" style="max-width:760px">';
		echo '<p><a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Review changes in branch editor', 'wp-branches-for-post' ) . '</a></p>';
		echo '<p>' . esc_html( get_the_title( $branch_id ) ) . ' → ' . esc_html( get_the_title( $original_id ) ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Review status:', 'wp-branches-for-post' ) . '</strong> ' . esc_html( $this->review_state_label( $branch_id ) ) . '</p>';
		$creator_id  = (int) get_post_meta( $branch_id, Branch_Service::META_CREATOR_USER_ID, true );
		$reviewer_id = (int) get_post_meta( $branch_id, self::META_REVIEW_BY, true );
		$creator     = $creator_id ? get_userdata( $creator_id ) : false;
		$reviewer    = $reviewer_id ? get_userdata( $reviewer_id ) : false;
		if ( $creator ) {
			echo '<p><strong>' . esc_html__( 'Branch creator:', 'wp-branches-for-post' ) . '</strong> ' . esc_html( $creator->display_name ) . '</p>';
		}
		if ( $reviewer ) {
			echo '<p><strong>' . esc_html__( 'Last reviewed by:', 'wp-branches-for-post' ) . '</strong> ' . esc_html( $reviewer->display_name ) . ' · ' . esc_html( (string) get_post_meta( $branch_id, self::META_REVIEWED_AT, true ) ) . ' UTC</p>';
		}
		$analysis = $this->branches->analyze_branch( $branch_id );
		$review   = $analysis['analysis'] ?? array();
		// translators: 1: branch changes, 2: original changes, 3: conflicts, 4: auto-mergeable fields.
		echo '<p>' . esc_html( sprintf( __( '%1$d branch changes · %2$d original changes · %3$d conflicts · %4$d auto-mergeable fields', 'wp-branches-for-post' ), count( $review['branch_changes'] ?? array() ), count( $review['original_changes'] ?? array() ), count( $review['conflicts'] ?? array() ), count( $review['auto_merged_fields'] ?? array() ) ) ) . '</p>';
		$proposed_choices = $this->resolution_proposal( $branch_id );
		if ( $proposed_choices && in_array( $state, array( 'pending', 'approved', 'rejected' ), true ) ) {
			echo '<h2>' . esc_html__( 'Proposed conflict resolutions', 'wp-branches-for-post' ) . '</h2><ul class="ul-disc">';
			foreach ( $proposed_choices as $field => $choice ) {
				echo '<li><code>' . esc_html( (string) $field ) . '</code>: ' . esc_html( 'original' === $choice ? __( 'Original now', 'wp-branches-for-post' ) : __( 'Branch now', 'wp-branches-for-post' ) ) . '</li>';
			}
			echo '</ul>';
		}
		if ( $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}
		if ( $scheduled ) {
			echo '<p>' . esc_html__( 'Scheduled (UTC):', 'wp-branches-for-post' ) . ' ' . esc_html( $scheduled ) . '</p>';
		}
		$last_error = (string) get_post_meta( $branch_id, self::META_SCHEDULE_ERROR, true );
		if ( $last_error ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $this->schedule_error_message( $last_error ) ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Changes to the original or branch after approval or scheduling invalidate the stored review. Scheduled merges use WP-Cron and require a working WordPress cron runner.', 'wp-branches-for-post' ) . '</p>';
		if ( Branch_Service::CONFLICT_CONFLICT === ( $analysis['state'] ?? '' ) ) {
			echo '<p class="description">' . esc_html__( 'Choose the conflict values in the branch editor before requesting review.', 'wp-branches-for-post' ) . '</p>';
		} else {
			$this->form( $branch_id, 'request', __( 'Request review', 'wp-branches-for-post' ) );
		}
		if ( $this->can_review( $branch_id ) && 'pending' === $state ) {
			echo '<p class="description">' . esc_html__( 'Open Review changes in the editor and inspect Base, Original and Branch before deciding. Approval applies only to the exact requested snapshot.', 'wp-branches-for-post' ) . '</p>';
			$this->form( $branch_id, 'approve', __( 'Approve current changes', 'wp-branches-for-post' ), true );
			$this->form( $branch_id, 'reject', __( 'Request changes', 'wp-branches-for-post' ), true );
		}
		echo '<h2>' . esc_html__( 'Schedule safe merge', 'wp-branches-for-post' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wbfp_workflow_' . $branch_id );
		echo '<input type="hidden" name="action" value="wbfp_workflow"><input type="hidden" name="branch_id" value="' . esc_attr( (string) $branch_id ) . '"><input type="hidden" name="operation" value="schedule">';
		echo '<label>' . esc_html__( 'Site-local date and time', 'wp-branches-for-post' ) . ' <input type="datetime-local" name="when" required></label> ';
		submit_button( __( 'Schedule merge', 'wp-branches-for-post' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( $scheduled ) {
			$this->form( $branch_id, 'cancel', __( 'Cancel scheduled merge', 'wp-branches-for-post' ) );
		}
		echo '</div>';
		if ( current_user_can( 'manage_options' ) ) {
			$this->settings_form();
		}
		echo '</div>';
	}

	/**
	 * List the pending reviews the current user is allowed to decide.
	 *
	 * @return void
	 */
	private function pending_review_queue(): void {
		$query = new \WP_Query(
			array(
				'post_type'      => array_values( get_post_types( array( 'show_ui' => true ), 'names' ) ),
				'post_status'    => 'draft',
				'posts_per_page' => 50,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The pending queue is intentionally bounded.
				'meta_key'       => self::META_REQUESTED_AT,
				'orderby'        => 'meta_value',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- A bounded editorial queue needs its workflow state.
				'meta_query'     => array(
					array(
						'key'     => self::META_STATE,
						'value'   => 'pending',
						'compare' => '=',
					),
				),
			)
		);
		echo '<h2>' . esc_html__( 'Pending editorial reviews', 'wp-branches-for-post' ) . '</h2><ul class="ul-disc">';
		$visible = 0;
		foreach ( $query->posts as $candidate ) {
			if ( ! $this->can_review( $candidate->ID ) ) {
				continue;
			}
			++$visible;
			$url = admin_url( 'tools.php?page=wbfp-workflow&branch_id=' . $candidate->ID );
			echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( get_the_title( $candidate->ID ) ) . '</a> <span class="description">' . esc_html( $candidate->post_modified ) . '</span></li>';
		}
		if ( ! $visible ) {
			echo '<li>' . esc_html__( 'No reviews requiring your approval in the most recent 50 submissions.', 'wp-branches-for-post' ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Render the site-wide approval setting. Callers check "manage_options" first.
	 *
	 * @return void
	 */
	private function settings_form(): void {
		echo '<hr><h2>' . esc_html__( 'Site-wide approval policy', 'wp-branches-for-post' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( 'wbfp_workflow_settings' );
		echo '<input type="hidden" name="wbfp_require_approval" value="0">';
		echo '<label><input type="checkbox" name="wbfp_require_approval" value="1" ' . checked( (bool) get_option( 'wbfp_require_approval', false ), true, false ) . '> ' . esc_html__( 'Require independent approval before every branch merge', 'wp-branches-for-post' ) . '</label>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Render a nonce-protected form for one workflow action.
	 *
	 * @param int    $branch_id Branch post ID.
	 * @param string $operation Operation name: request, approve, reject or cancel.
	 * @param string $label     Submit button label.
	 * @param bool   $feedback  Whether to show the review note field.
	 * @return void
	 */
	private function form( int $branch_id, string $operation, string $label, bool $feedback = false ): void {
		echo '<form method="post" style="margin:12px 0" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wbfp_workflow_' . $branch_id );
		echo '<input type="hidden" name="action" value="wbfp_workflow"><input type="hidden" name="branch_id" value="' . esc_attr( (string) $branch_id ) . '"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '">';
		if ( $feedback ) {
			echo '<label>' . esc_html__( 'Review note', 'wp-branches-for-post' ) . ' <textarea name="note" rows="2" cols="45"></textarea></label> ';
		}
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Handle the workflow forms posted from the Tools screen.
	 *
	 * @return void
	 */
	public function admin_action(): void {
		$branch_id = isset( $_POST['branch_id'] ) ? absint( wp_unslash( $_POST['branch_id'] ) ) : 0;
		check_admin_referer( 'wbfp_workflow_' . $branch_id );
		$op     = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$note   = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$when   = isset( $_POST['when'] ) ? sanitize_text_field( wp_unslash( $_POST['when'] ) ) : '';
		$result = $this->operate( $branch_id, $op, $note, $when );
		if ( is_wp_error( $result ) ) {
			set_transient( 'wbfp_workflow_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=wbfp-workflow&branch_id=' . $branch_id ) );
		exit;
	}

	/**
	 * Translated, human-readable review status of a branch.
	 *
	 * An approval that no longer matches the current content is reported as out
	 * of date rather than approved.
	 *
	 * @param int $branch_id Branch post ID.
	 * @return string
	 */
	private function review_state_label( int $branch_id ): string {
		if ( $this->is_approved( $branch_id ) ) {
			return __( 'Approved', 'wp-branches-for-post' );
		}

		switch ( (string) get_post_meta( $branch_id, self::META_STATE, true ) ) {
			case 'approved':
				return __( 'Approval out of date', 'wp-branches-for-post' );
			case 'pending':
				return __( 'Pending review', 'wp-branches-for-post' );
			case 'rejected':
				return __( 'Changes requested', 'wp-branches-for-post' );
			default:
				return __( 'Not requested', 'wp-branches-for-post' );
		}
	}

	/**
	 * Translate the error code stored by a failed scheduled merge.
	 *
	 * The code is stored instead of the message so that each reader sees it in
	 * their own language.
	 *
	 * @param string $code Stored WP_Error code.
	 * @return string
	 */
	private function schedule_error_message( string $code ): string {
		switch ( $code ) {
			case 'wbfp_schedule_stale':
				return __( 'The scheduled merge did not run because the content changed after it was scheduled.', 'wp-branches-for-post' );
			case 'wbfp_schedule_permission_changed':
				return __( 'The scheduled merge did not run because the person who scheduled it can no longer edit this branch.', 'wp-branches-for-post' );
			case 'wbfp_approval_required':
				return __( 'This branch needs approval for its current contents before it can be merged.', 'wp-branches-for-post' );
			case 'wbfp_merge_conflict':
				return __( 'The branch and original contain overlapping changes. Review the detected conflicts before forcing the merge.', 'wp-branches-for-post' );
			default:
				return sprintf(
					/* translators: %s: internal error code. */
					__( 'The scheduled merge could not be completed (error code: %s).', 'wp-branches-for-post' ),
					$code
				);
		}
	}

	/**
	 * Show escaped, per-user workflow errors in context and clear the notice.
	 *
	 * @return void
	 */
	private function render_feedback(): void {
		$key   = 'wbfp_workflow_error_' . get_current_user_id();
		$error = get_transient( $key );
		if ( ! is_string( $error ) || '' === $error ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $error ) . '</p></div>';
	}

	/**
	 * Run one workflow operation, so that forms and REST share the same validation.
	 *
	 * @param int                  $branch_id   Branch post ID.
	 * @param string               $action      One of request, approve, reject, schedule or cancel.
	 * @param string               $note        Review feedback, used by approve and reject.
	 * @param string               $when        Site-local "Y-m-d\TH:i" time, used by schedule.
	 * @param array<string,string> $resolutions Conflict choices, used by request.
	 * @return true|\WP_Error
	 */
	private function operate( int $branch_id, string $action, string $note = '', string $when = '', array $resolutions = array() ) {
		switch ( $action ) {
			case 'request':
				return $this->request_review( $branch_id, $resolutions );
			case 'approve':
				return $this->decide( $branch_id, true, $note );
			case 'reject':
				return $this->decide( $branch_id, false, $note );
			case 'cancel':
				return $this->cancel( $branch_id );
			case 'schedule':
				$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\\TH:i', $when, wp_timezone() );
				if ( ! $date || $date->format( 'Y-m-d\\TH:i' ) !== $when ) {
					return new \WP_Error( 'wbfp_schedule_invalid', __( 'Enter a valid site-local date and time.', 'wp-branches-for-post' ), array( 'status' => 400 ) );
				}
				return $this->schedule( $branch_id, $date->getTimestamp() );
			default:
				return new \WP_Error( 'wbfp_workflow_unknown_action', __( 'Unknown workflow operation.', 'wp-branches-for-post' ), array( 'status' => 400 ) );
		}
	}

	/**
	 * Return the workflow state of a branch without exposing internal fingerprints.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_status( \WP_REST_Request $request ) {
		$branch_id = (int) $request['id'];
		if ( ! $this->can_edit( $branch_id ) ) {
			return new \WP_Error( 'wbfp_review_denied', __( 'You cannot view this workflow.', 'wp-branches-for-post' ), array( 'status' => 403 ) );
		}
		$schedule_error = (string) get_post_meta( $branch_id, self::META_SCHEDULE_ERROR, true );
		return rest_ensure_response(
			array(
				'requires_approval'      => self::requires_approval( $branch_id, $this->branches->get_original_id( $branch_id ) ),
				'state'                  => (string) get_post_meta( $branch_id, self::META_STATE, true ),
				'state_label'            => $this->review_state_label( $branch_id ),
				'is_approved'            => $this->is_approved( $branch_id ),
				'proposed_resolutions'   => $this->resolution_proposal( $branch_id ),
				'can_review'             => $this->can_review( $branch_id ),
				'requested_at_gmt'       => (string) get_post_meta( $branch_id, self::META_REQUESTED_AT, true ),
				'reviewed_at_gmt'        => (string) get_post_meta( $branch_id, self::META_REVIEWED_AT, true ),
				'scheduled_at_gmt'       => (string) get_post_meta( $branch_id, self::META_SCHEDULE_AT, true ),
				'site_timezone'          => wp_timezone_string(),
				'schedule_error'         => $schedule_error,
				'schedule_error_message' => '' !== $schedule_error ? $this->schedule_error_message( $schedule_error ) : '',
				'edit_url'               => admin_url( 'tools.php?page=wbfp-workflow&branch_id=' . $branch_id ),
			)
		);
	}

	/**
	 * Register the REST routes that read and change the workflow of a branch.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			'wbfp/v1',
			'/branches/(?P<id>\\d+)/workflow',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => function ( \WP_REST_Request $request ): bool {
					return $this->can_edit( (int) $request['id'] );
				},
				'callback'            => array( $this, 'rest_status' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			'wbfp/v1',
			'/branches/(?P<id>\\d+)/workflow',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => function ( \WP_REST_Request $request ): bool {
					return $this->can_edit( (int) $request['id'] );
				},
				'callback'            => function ( \WP_REST_Request $request ) {
					$result = $this->operate(
						(int) $request['id'],
						sanitize_key( (string) $request->get_param( 'operation' ) ),
						(string) $request->get_param( 'note' ),
						(string) $request->get_param( 'when' ),
						(array) ( $request->get_param( 'conflict_resolutions' ) ?? array() )
					);
					return is_wp_error( $result ) ? $result : rest_ensure_response(
						array(
							'success'  => true,
							'approved' => $this->is_approved( (int) $request['id'] ),
						)
					);
				},
				'args'                => array(
					'id'                   => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'operation'            => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'request', 'approve', 'reject', 'schedule', 'cancel' ),
					),
					'note'                 => array(
						'type'    => 'string',
						'default' => '',
					),
					'when'                 => array(
						'type'    => 'string',
						'default' => '',
					),
					'conflict_resolutions' => array(
						'type'                 => 'object',
						'additionalProperties' => array(
							'type' => 'string',
							'enum' => array( 'original', 'branch' ),
						),
					),
				),
			)
		);
	}
}
