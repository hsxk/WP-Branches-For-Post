import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import {
	createElement,
	Fragment,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';

const el = createElement;
const apiErrorMessage = ( error ) =>
	error?.message ||
	__(
		'WP Branches For Post could not complete the request.',
		'wp-branches-for-post'
	);

const pathLabel = ( path ) => {
	const labels = {
		'post.post_title': __( 'Title', 'wp-branches-for-post' ),
		'post.post_content': __( 'Content', 'wp-branches-for-post' ),
		'post.post_excerpt': __( 'Excerpt', 'wp-branches-for-post' ),
		'post.menu_order': __( 'Menu order', 'wp-branches-for-post' ),
		'post.comment_status': __( 'Comment status', 'wp-branches-for-post' ),
		'post.ping_status': __( 'Ping status', 'wp-branches-for-post' ),
		'post.post_password': __( 'Password', 'wp-branches-for-post' ),
		'identity.post_status': __(
			'Publication status',
			'wp-branches-for-post'
		),
		'identity.post_name': __( 'Slug', 'wp-branches-for-post' ),
		'identity.post_author': __( 'Author', 'wp-branches-for-post' ),
		'identity.post_parent': __( 'Parent', 'wp-branches-for-post' ),
		'identity.post_type': __( 'Post type', 'wp-branches-for-post' ),
	};
	if ( labels[ path ] ) {
		return labels[ path ];
	}
	if ( path.startsWith( 'meta.' ) ) {
		return sprintf(
			/* translators: %s: post meta key. */
			__( 'Metadata: %s', 'wp-branches-for-post' ),
			path.slice( 5 )
		);
	}
	if ( path.startsWith( 'taxonomies.' ) ) {
		return sprintf(
			/* translators: %s: taxonomy slug. */
			__( 'Taxonomy: %s', 'wp-branches-for-post' ),
			path.slice( 11 )
		);
	}
	return path;
};

const stateLabel = ( state ) => {
	const labels = {
		clean: __( 'Ready', 'wp-branches-for-post' ),
		informational: __(
			'Ready · original identity changed',
			'wp-branches-for-post'
		),
		rebase_available: __(
			'Original updated · safe to refresh branch',
			'wp-branches-for-post'
		),
		conflict: __( 'Needs conflict review', 'wp-branches-for-post' ),
		changed: __( 'Original changed', 'wp-branches-for-post' ),
		unknown: __( 'Legacy branch', 'wp-branches-for-post' ),
		missing: __( 'Original unavailable', 'wp-branches-for-post' ),
	};
	return labels[ state ] || state;
};

function ChangeList( { title, paths, danger = false } ) {
	if ( ! paths?.length ) {
		return null;
	}
	return el(
		'div',
		{
			className: danger
				? 'wbfp-review-group wbfp-review-group--danger'
				: 'wbfp-review-group',
		},
		el( 'strong', null, title ),
		el(
			'ul',
			null,
			paths.map( ( path ) =>
				el( 'li', { key: path }, pathLabel( path ) )
			)
		)
	);
}

function ReviewValues( { values, conflicts = [] } ) {
	if ( ! values || ! Object.keys( values ).length ) {
		return null;
	}

	const version = ( label, text, previewUrl ) =>
		el(
			'div',
			{ className: 'wbfp-compare__version' },
			el( 'span', null, label ),
			previewUrl &&
				el( 'img', {
					className: 'wbfp-compare__thumbnail',
					src: previewUrl,
					alt: '',
				} ),
			el( 'pre', null, text || '—' )
		);

	return el(
		'div',
		{ className: 'wbfp-compare' },
		el(
			'strong',
			null,
			__( 'Three-way comparison', 'wp-branches-for-post' )
		),
		...Object.entries( values ).map( ( [ path, value ] ) =>
			el(
				'details',
				{
					key: path,
					className: conflicts.includes( path )
						? 'wbfp-compare__field wbfp-compare__field--conflict'
						: 'wbfp-compare__field',
				},
				el(
					'summary',
					null,
					value.label || pathLabel( path ),
					conflicts.includes( path ) &&
						el(
							'span',
							{ className: 'wbfp-compare__warning' },
							__( 'Conflicts', 'wp-branches-for-post' )
						)
				),
				version(
					__( 'Base', 'wp-branches-for-post' ),
					value.base,
					value.base_preview_url
				),
				version(
					__( 'Original now', 'wp-branches-for-post' ),
					value.original,
					value.original_preview_url
				),
				version(
					__( 'Branch now', 'wp-branches-for-post' ),
					value.branch,
					value.branch_preview_url
				)
			)
		)
	);
}

function BranchPanel() {
	const editor = useSelect( ( select ) => {
		const store = select( 'core/editor' );
		return {
			postId: store.getCurrentPostId(),
			dirty: store.isEditedPostDirty(),
			saving: store.isSavingPost(),
		};
	}, [] );
	const { savePost } = useDispatch( 'core/editor' );
	const [ status, setStatus ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ reviewOpen, setReviewOpen ] = useState( false );
	const [ confirmAction, setConfirmAction ] = useState( null );
	const [ workflow, setWorkflow ] = useState( null );
	const [ workflowOpen, setWorkflowOpen ] = useState( false );
	const [ reviewNote, setReviewNote ] = useState( '' );
	const [ scheduleTime, setScheduleTime ] = useState( '' );
	const [ workflowMessage, setWorkflowMessage ] = useState( '' );
	const [ conflictChoices, setConflictChoices ] = useState( {} );
	const [ selectiveConfirm, setSelectiveConfirm ] = useState( false );

	const refreshStatus = async () => {
		if ( ! editor.postId ) {
			return null;
		}
		const result = await apiFetch( {
			path: `/wbfp/v1/posts/${ editor.postId }/status`,
		} );
		setStatus( result );
		return result;
	};

	useEffect( () => {
		if ( ! editor.postId ) {
			return;
		}
		let active = true;
		apiFetch( { path: `/wbfp/v1/posts/${ editor.postId }/status` } )
			.then( ( result ) => active && setStatus( result ) )
			.catch(
				( requestError ) =>
					active && setError( apiErrorMessage( requestError ) )
			);
		return () => {
			active = false;
		};
	}, [ editor.postId ] );

	const refreshWorkflow = async ( postId = editor.postId ) => {
		const result = await apiFetch( {
			path: `/wbfp/v1/branches/${ postId }/workflow`,
		} );
		setWorkflow( result );
		return result;
	};

	useEffect( () => {
		if ( status?.type !== 'branch' || ! editor.postId ) {
			setWorkflow( null );
			return;
		}
		let active = true;
		setWorkflow( null );
		apiFetch( {
			path: `/wbfp/v1/branches/${ editor.postId }/workflow`,
		} )
			.then( ( result ) => active && setWorkflow( result ) )
			.catch(
				( requestError ) =>
					active && setError( apiErrorMessage( requestError ) )
			);
		return () => {
			active = false;
		};
	}, [ editor.postId, status?.type ] );

	const workflowAction = async ( operation ) => {
		if ( ! editor.postId || editor.dirty || editor.saving || busy ) {
			setError(
				__(
					'Save changes before requesting review or scheduling a merge.',
					'wp-branches-for-post'
				)
			);
			return;
		}
		if (
			[ 'approve', 'reject' ].includes( operation ) &&
			( ! workflow?.can_review || workflow?.state !== 'pending' )
		) {
			return;
		}
		setBusy( true );
		setError( '' );
		setWorkflowMessage( '' );
		try {
			await apiFetch( {
				path: `/wbfp/v1/branches/${ editor.postId }/workflow`,
				method: 'POST',
				data: {
					operation,
					note: [ 'approve', 'reject' ].includes( operation )
						? reviewNote
						: '',
					when: operation === 'schedule' ? scheduleTime : '',
					...( operation === 'request' &&
					status?.conflict === 'conflict'
						? { conflict_resolutions: conflictChoices }
						: {} ),
				},
			} );
			const [ nextWorkflow ] = await Promise.all( [
				refreshWorkflow(),
				refreshStatus(),
			] );
			let resultMessage = `${ __( 'Review status:', 'wp-branches-for-post' ) } ${ nextWorkflow.state_label || '' }`;
			if ( operation === 'schedule' ) {
				resultMessage = `${ __( 'Scheduled (UTC):', 'wp-branches-for-post' ) } ${ nextWorkflow.scheduled_at_gmt || '' }`;
			} else if ( operation === 'cancel' ) {
				resultMessage = __(
					'Scheduled merge cancelled.',
					'wp-branches-for-post'
				);
			}
			setWorkflowMessage( resultMessage );
			if ( nextWorkflow.state !== 'pending' ) {
				setReviewNote( '' );
			}
		} catch ( requestError ) {
			setError( apiErrorMessage( requestError ) );
			try {
				await refreshWorkflow();
			} catch {
				// The initial error remains visible; never invent success.
			}
		} finally {
			setBusy( false );
		}
	};

	const saveBranchIfNeeded = async () => {
		if ( ! editor.dirty ) {
			return;
		}
		await savePost();
	};

	const createBranch = async () => {
		if ( editor.dirty ) {
			setError(
				__(
					'Save or discard the current edits to the original before creating a branch. This prevents unpublished editor changes from being mistaken for the branch baseline.',
					'wp-branches-for-post'
				)
			);
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			const result = await apiFetch( {
				path: `/wbfp/v1/posts/${ editor.postId }/branches`,
				method: 'POST',
			} );
			window.location.assign( result.edit_url );
		} catch ( requestError ) {
			setError( apiErrorMessage( requestError ) );
			setBusy( false );
		}
	};

	const toggleReview = async () => {
		if ( reviewOpen ) {
			setReviewOpen( false );
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			if ( status?.type === 'branch' ) {
				await saveBranchIfNeeded();
				await refreshStatus();
			}
			setReviewOpen( true );
		} catch ( requestError ) {
			setError( apiErrorMessage( requestError ) );
		} finally {
			setBusy( false );
		}
	};

	const rebaseBranch = async () => {
		setBusy( true );
		setError( '' );
		try {
			await saveBranchIfNeeded();
			await apiFetch( {
				path: `/wbfp/v1/branches/${ editor.postId }/rebase`,
				method: 'POST',
			} );
			window.location.reload();
		} catch ( requestError ) {
			setError( apiErrorMessage( requestError ) );
		} finally {
			setBusy( false );
		}
	};

	const mergeBranch = async ( force = false, resolutions = null ) => {
		const reviewedToken = status?.review_token || '';
		setBusy( true );
		setError( '' );
		try {
			await saveBranchIfNeeded();
			const fresh = await refreshStatus();
			const reviewChanged =
				! reviewedToken ||
				! fresh?.review_token ||
				fresh.review_token !== reviewedToken;
			const blocked = [
				'conflict',
				'changed',
				'unknown',
				'missing',
			].includes( fresh?.conflict );
			const selected =
				resolutions && Object.keys( resolutions ).length > 0;
			const matching =
				selected &&
				fresh?.conflict === 'conflict' &&
				fresh?.review?.conflicts?.length ===
					Object.keys( resolutions ).length &&
				fresh.review.conflicts.every( ( path ) => resolutions[ path ] );
			if ( reviewChanged || ( blocked && ! force && ! matching ) ) {
				setReviewOpen( true );
				setError(
					__(
						'The review state changed after saving. Review the latest conflicts before merging.',
						'wp-branches-for-post'
					)
				);
				return;
			}
			const result = await apiFetch( {
				path: `/wbfp/v1/branches/${ editor.postId }/merge`,
				method: 'POST',
				data: {
					force,
					review_token: fresh.review_token,
					...( selected
						? { conflict_resolutions: resolutions }
						: {} ),
				},
			} );
			window.location.assign( result.edit_url );
		} catch ( requestError ) {
			setError( apiErrorMessage( requestError ) );
		} finally {
			setBusy( false );
		}
	};

	const discardBranch = async () => {
		setBusy( true );
		setError( '' );
		try {
			const result = await apiFetch( {
				path: `/wbfp/v1/branches/${ editor.postId }`,
				method: 'DELETE',
			} );
			window.location.assign( result.edit_url || 'edit.php' );
		} catch ( requestError ) {
			setError( apiErrorMessage( requestError ) );
			setBusy( false );
		}
	};

	let content = el( Spinner );

	if ( status?.type === 'original' ) {
		const branchCards = status.branches?.map( ( branch ) =>
			el(
				'li',
				{ key: branch.id, className: 'wbfp-branch-card' },
				el(
					'div',
					{ className: 'wbfp-branch-card__head' },
					el(
						'div',
						{ className: 'wbfp-branch-card__identity' },
						el(
							'a',
							{ href: branch.edit_url },
							branch.title ||
								sprintf(
									/* translators: %d: branch post ID. */
									__( 'Branch #%d', 'wp-branches-for-post' ),
									branch.id
								)
						),
						el(
							'span',
							{ className: 'wbfp-branch-card__id' },
							sprintf(
								/* translators: %d: branch post ID. */
								__( 'Branch #%d', 'wp-branches-for-post' ),
								branch.id
							)
						)
					),
					el(
						'span',
						{
							className: `wbfp-state wbfp-state--${ branch.conflict }`,
						},
						stateLabel( branch.conflict )
					)
				),
				( branch.creator || branch.modified_human ) &&
					el(
						'div',
						{ className: 'wbfp-meta wbfp-branch-card__meta' },
						branch.creator &&
							el(
								'span',
								null,
								sprintf(
									/* translators: %s: branch creator display name. */
									__(
										'Created by %s',
										'wp-branches-for-post'
									),
									branch.creator
								)
							),
						branch.modified_human &&
							el( 'span', null, branch.modified_human )
					),
				el(
					'div',
					{ className: 'wbfp-meta' },
					sprintf(
						/* translators: 1: number of branch changes, 2: number of conflicts. */
						__(
							'%1$d branch changes · %2$d conflicts',
							'wp-branches-for-post'
						),
						branch.branch_changes || 0,
						branch.conflicts || 0
					)
				)
			)
		);
		content = el(
			Fragment,
			null,
			el(
				'p',
				null,
				__(
					'Edit safely in a separate draft. The published post stays unchanged until you merge the branch.',
					'wp-branches-for-post'
				)
			),
			editor.dirty &&
				el(
					Notice,
					{ status: 'warning', isDismissible: false },
					__(
						'This original has unsaved editor changes. Save or discard them before creating a branch so the baseline matches the saved public post.',
						'wp-branches-for-post'
					)
				),
			status.can_create &&
				el(
					Button,
					{
						variant: 'primary',
						onClick: createBranch,
						disabled: busy || editor.dirty || editor.saving,
					},
					busy
						? __( 'Creating…', 'wp-branches-for-post' )
						: __( 'Create branch', 'wp-branches-for-post' )
				),
			status.branches?.length > 0 &&
				el(
					'div',
					{ className: 'wbfp-existing-branches' },
					el(
						'strong',
						null,
						__( 'Existing branches', 'wp-branches-for-post' ),
						` (${ status.branches.length })`
					),
					el( 'ul', null, branchCards )
				)
		);
	} else if ( status?.type === 'branch' ) {
		const state = status.conflict;
		const review = status.review || {};
		const hardConflict = [
			'conflict',
			'changed',
			'unknown',
			'missing',
		].includes( state );
		const hasBranchChanges =
			status.legacy || ( review.branch_changes?.length || 0 ) > 0;
		const selectablePaths = [
			'post.post_title',
			'post.post_excerpt',
			'post.post_content',
			'post.menu_order',
			'post.comment_status',
			'post.ping_status',
		];
		const conflicts = review.conflicts || [];
		const canSelectConflicts =
			state === 'conflict' &&
			conflicts.length > 0 &&
			conflicts.every(
				( path ) =>
					selectablePaths.includes( path ) &&
					Object.prototype.hasOwnProperty.call(
						status.review_values || {},
						path
					)
			);
		const selectedResolutions =
			workflow?.state === 'pending' || workflow?.state === 'approved'
				? workflow.proposed_resolutions || {}
				: conflictChoices;
		const allConflictsSelected =
			canSelectConflicts &&
			conflicts.every(
				( path ) =>
					selectedResolutions[ path ] === 'original' ||
					selectedResolutions[ path ] === 'branch'
			);
		const approvedForMerge =
			! workflow?.requires_approval || workflow?.is_approved;
		const reviewPanel =
			reviewOpen &&
			el(
				'div',
				{ className: 'wbfp-review' },
				el(
					'div',
					{ className: 'wbfp-review__title' },
					__( 'Merge review', 'wp-branches-for-post' )
				),
				status.legacy &&
					el(
						Notice,
						{ status: 'warning', isDismissible: false },
						__(
							'This branch predates three-way snapshots, so detailed change comparison is unavailable. Force merge only after manually reviewing the original.',
							'wp-branches-for-post'
						)
					),
				el( ChangeList, {
					title: __( 'Branch changes', 'wp-branches-for-post' ),
					paths: review.branch_changes,
				} ),
				el( ChangeList, {
					title: __(
						'Original changes since branch creation',
						'wp-branches-for-post'
					),
					paths: review.original_changes,
				} ),
				el( ChangeList, {
					title: __( 'Conflicts', 'wp-branches-for-post' ),
					paths: review.conflicts,
					danger: true,
				} ),
				el( ChangeList, {
					title: __(
						'Original identity changes preserved by merge',
						'wp-branches-for-post'
					),
					paths: review.informational_changes,
				} ),
				el( ReviewValues, {
					values: status.review_values,
					conflicts: review.conflicts,
				} ),
				status.can_force_merge &&
					canSelectConflicts &&
					el(
						'fieldset',
						{ className: 'wbfp-resolution' },
						el(
							'legend',
							null,
							__(
								'Resolve each conflicting field',
								'wp-branches-for-post'
							)
						),
						el(
							'p',
							{ className: 'wbfp-meta' },
							__(
								'Other non-conflicting edits remain preserved. Inspect the values above.',
								'wp-branches-for-post'
							)
						),
						...conflicts.map( ( path ) =>
							el(
								'label',
								{
									key: path,
									className: 'wbfp-resolution__field',
								},
								el( 'strong', null, pathLabel( path ) ),
								el(
									'select',
									{
										value:
											selectedResolutions[ path ] || '',
										onChange: ( event ) =>
											setConflictChoices(
												( previous ) => ( {
													...previous,
													[ path ]:
														event.target.value,
												} )
											),
										disabled:
											busy ||
											editor.dirty ||
											editor.saving ||
											workflow?.state === 'pending' ||
											workflow?.state === 'approved',
									},
									el(
										'option',
										{ value: '' },
										__( 'Choose', 'wp-branches-for-post' )
									),
									el(
										'option',
										{ value: 'original' },
										__(
											'Original now',
											'wp-branches-for-post'
										)
									),
									el(
										'option',
										{ value: 'branch' },
										__(
											'Branch now',
											'wp-branches-for-post'
										)
									)
								)
							)
						),
						el(
							Button,
							{
								variant: 'primary',
								onClick: () => setSelectiveConfirm( true ),
								disabled:
									! allConflictsSelected ||
									! approvedForMerge ||
									busy ||
									editor.dirty ||
									editor.saving,
							},
							__(
								'Merge selected values',
								'wp-branches-for-post'
							)
						)
					),
				! status.legacy &&
					! review.branch_changes?.length &&
					el(
						'p',
						{ className: 'wbfp-meta' },
						__(
							'No mergeable branch changes are currently detected.',
							'wp-branches-for-post'
						)
					),
				el(
					'div',
					{ className: 'wbfp-review__actions' },
					status.can_merge &&
						! hardConflict &&
						hasBranchChanges &&
						el(
							Button,
							{
								variant: 'primary',
								onClick: () => mergeBranch( false ),
								disabled: busy || editor.saving,
							},
							busy
								? __(
										'Saving and merging…',
										'wp-branches-for-post'
									)
								: __(
										'Save & merge into original',
										'wp-branches-for-post'
									)
						),
					status.can_merge &&
						hardConflict &&
						status.can_force_merge &&
						! workflow?.requires_approval &&
						state !== 'missing' &&
						el(
							Button,
							{
								variant: 'secondary',
								isDestructive: true,
								onClick: () => setConfirmAction( 'force' ),
								disabled: busy || editor.saving,
							},
							busy
								? __(
										'Saving and merging…',
										'wp-branches-for-post'
									)
								: __(
										'Force merge reviewed conflicts',
										'wp-branches-for-post'
									)
						)
				)
			);

		let stateNotice = null;
		if ( state === 'rebase_available' ) {
			stateNotice = el(
				Notice,
				{ status: 'info', isDismissible: false },
				__(
					'The original has newer, non-conflicting changes. You can update this branch first, or review and merge while preserving those original changes.',
					'wp-branches-for-post'
				)
			);
		} else if ( state === 'informational' ) {
			stateNotice = el(
				Notice,
				{ status: 'info', isDismissible: false },
				__(
					'The original identity changed (for example status, slug, author, or parent). Those changes are preserved and are not overwritten by this branch.',
					'wp-branches-for-post'
				)
			);
		} else if ( state === 'conflict' ) {
			stateNotice = el(
				Notice,
				{ status: 'warning', isDismissible: false },
				__(
					'The branch and original changed the same data differently. Review the conflicts before deciding whether to force merge.',
					'wp-branches-for-post'
				)
			);
		} else if ( state === 'changed' || state === 'unknown' ) {
			stateNotice = el(
				Notice,
				{ status: 'warning', isDismissible: false },
				__(
					'This older branch cannot provide a precise three-way comparison. Review the original manually before forcing a merge.',
					'wp-branches-for-post'
				)
			);
		} else if ( state === 'missing' ) {
			stateNotice = el(
				Notice,
				{ status: 'error', isDismissible: false },
				__(
					'The original post is unavailable. This branch cannot be merged.',
					'wp-branches-for-post'
				)
			);
		}

		content = el(
			Fragment,
			null,
			el(
				'p',
				null,
				__(
					'This draft is isolated from the public original.',
					'wp-branches-for-post'
				),
				status.original_edit_url &&
					el(
						Fragment,
						null,
						' ',
						el(
							'a',
							{ href: status.original_edit_url },
							__( 'Open original', 'wp-branches-for-post' )
						)
					)
			),
			status.creator &&
				el(
					'p',
					{ className: 'wbfp-meta' },
					sprintf(
						/* translators: %s: branch creator display name. */
						__( 'Created by %s', 'wp-branches-for-post' ),
						status.creator
					)
				),
			el(
				'div',
				{ className: `wbfp-state wbfp-state--${ state }` },
				stateLabel( state )
			),
			status.synced_pattern_count > 0 &&
				el(
					Notice,
					{ status: 'warning', isDismissible: false },
					sprintf(
						/* translators: %d: number of synced patterns referenced by the branch. */
						_n(
							'This branch references %d synced pattern. Editing a synced pattern is global in WordPress and is not isolated by the branch.',
							'This branch references %d synced patterns. Editing a synced pattern is global in WordPress and is not isolated by the branch.',
							status.synced_pattern_count,
							'wp-branches-for-post'
						),
						status.synced_pattern_count
					)
				),
			stateNotice,
			el(
				'div',
				{ className: 'wbfp-preview-links' },
				status.branch_preview_url &&
					el(
						'a',
						{
							href: status.branch_preview_url,
							target: '_blank',
							rel: 'noreferrer',
						},
						__( 'Preview branch', 'wp-branches-for-post' )
					),
				status.original_preview_url &&
					el(
						'a',
						{
							href: status.original_preview_url,
							target: '_blank',
							rel: 'noreferrer',
						},
						__( 'View original', 'wp-branches-for-post' )
					)
			),
			el(
				'section',
				{ className: 'wbfp-workflow' },
				el(
					'div',
					{ className: 'wbfp-workflow__head' },
					el(
						'strong',
						null,
						__( 'Branch Workflow', 'wp-branches-for-post' )
					),
					el(
						Button,
						{
							variant: 'tertiary',
							onClick: () => setWorkflowOpen( ! workflowOpen ),
							'aria-expanded': workflowOpen,
							'aria-controls': 'wbfp-workflow-details',
						},
						workflowOpen
							? __( 'Cancel', 'wp-branches-for-post' )
							: __( 'Review / schedule', 'wp-branches-for-post' )
					)
				),
				workflow &&
					el(
						'div',
						{ className: 'wbfp-workflow__summary' },
						el(
							'span',
							null,
							__( 'Review status:', 'wp-branches-for-post' ),
							' ',
							workflow.is_approved
								? __( 'Ready', 'wp-branches-for-post' )
								: workflow.state_label
						),
						workflow.scheduled_at_gmt &&
							el(
								'span',
								null,
								__(
									'Scheduled (UTC):',
									'wp-branches-for-post'
								),
								' ',
								workflow.scheduled_at_gmt
							)
					),
				workflowOpen &&
					el(
						'div',
						{
							id: 'wbfp-workflow-details',
							className: 'wbfp-workflow__details',
						},
						workflowMessage &&
							el(
								Notice,
								{ status: 'success', isDismissible: false },
								workflowMessage
							),
						workflow?.schedule_error &&
							el(
								Notice,
								{ status: 'warning', isDismissible: false },
								workflow.schedule_error_message
							),
						workflow?.requires_approval &&
							! workflow.is_approved &&
							el(
								Notice,
								{ status: 'warning', isDismissible: false },
								__(
									'This branch needs approval for its current contents before it can be merged.',
									'wp-branches-for-post'
								)
							),
						el(
							'p',
							{ className: 'wbfp-meta' },
							__(
								'Open Review changes in the editor and inspect Base, Original and Branch before deciding. Approval applies only to the exact requested snapshot.',
								'wp-branches-for-post'
							)
						),
						! reviewOpen &&
							el(
								Button,
								{
									variant: 'secondary',
									onClick: toggleReview,
									disabled: busy,
								},
								__( 'Review changes', 'wp-branches-for-post' )
							),
						el(
							'div',
							{ className: 'wbfp-workflow__actions' },
							el(
								Button,
								{
									variant: 'secondary',
									onClick: () => workflowAction( 'request' ),
									disabled:
										busy ||
										editor.dirty ||
										editor.saving ||
										! hasBranchChanges ||
										! workflow ||
										( state === 'conflict' &&
											( ! canSelectConflicts ||
												! conflicts.every( ( path ) =>
													[
														'original',
														'branch',
													].includes(
														conflictChoices[ path ]
													)
												) ) ) ||
										workflow?.state === 'pending',
								},
								__( 'Request review', 'wp-branches-for-post' )
							),
							workflow?.can_review &&
								workflow?.state === 'pending' &&
								el(
									Fragment,
									null,
									el(
										'label',
										{ className: 'wbfp-workflow__label' },
										__(
											'Review note',
											'wp-branches-for-post'
										),
										el( 'textarea', {
											value: reviewNote,
											rows: 2,
											onChange: ( event ) =>
												setReviewNote(
													event.target.value
												),
											disabled:
												busy ||
												editor.saving ||
												editor.dirty,
										} )
									),
									el(
										'div',
										{
											className:
												'wbfp-workflow__action-row',
										},
										el(
											Button,
											{
												variant: 'primary',
												onClick: () =>
													workflowAction( 'approve' ),
												disabled:
													busy ||
													editor.dirty ||
													editor.saving ||
													( hardConflict &&
														( ! canSelectConflicts ||
															! allConflictsSelected ) ) ||
													! hasBranchChanges,
											},
											__(
												'Approve current changes',
												'wp-branches-for-post'
											)
										),
										el(
											Button,
											{
												variant: 'secondary',
												onClick: () =>
													workflowAction( 'reject' ),
												disabled:
													busy ||
													editor.dirty ||
													editor.saving,
											},
											__(
												'Request changes',
												'wp-branches-for-post'
											)
										)
									)
								),
							el(
								'label',
								{ className: 'wbfp-workflow__label' },
								__(
									'Site-local date and time',
									'wp-branches-for-post'
								),
								workflow?.site_timezone &&
									el(
										'span',
										{ className: 'wbfp-meta' },
										workflow.site_timezone
									),
								el( 'input', {
									type: 'datetime-local',
									value: scheduleTime,
									onChange: ( event ) =>
										setScheduleTime( event.target.value ),
									disabled:
										busy || editor.saving || editor.dirty,
								} )
							),
							el(
								'div',
								{ className: 'wbfp-workflow__action-row' },
								el(
									Button,
									{
										variant: 'secondary',
										onClick: () =>
											workflowAction( 'schedule' ),
										disabled:
											busy ||
											editor.saving ||
											editor.dirty ||
											! workflow ||
											! scheduleTime ||
											hardConflict ||
											! hasBranchChanges ||
											( workflow?.requires_approval &&
												! workflow?.is_approved ),
									},
									__(
										'Schedule merge',
										'wp-branches-for-post'
									)
								),
								workflow?.scheduled_at_gmt &&
									el(
										Button,
										{
											variant: 'tertiary',
											onClick: () =>
												workflowAction( 'cancel' ),
											disabled:
												busy ||
												editor.saving ||
												editor.dirty,
										},
										__(
											'Cancel scheduled merge',
											'wp-branches-for-post'
										)
									)
							)
						),
						el(
							'a',
							{ href: workflow?.edit_url || '#' },
							__(
								'Branch review & schedule',
								'wp-branches-for-post'
							)
						)
					)
			),
			status.can_rebase &&
				el(
					Button,
					{
						variant: 'secondary',
						onClick: rebaseBranch,
						disabled: busy || editor.saving,
					},
					busy
						? __( 'Updating…', 'wp-branches-for-post' )
						: __(
								'Update branch from original',
								'wp-branches-for-post'
							)
				),
			el(
				'div',
				{ className: 'wbfp-actions' },
				el(
					Button,
					{
						variant: reviewOpen ? 'secondary' : 'primary',
						onClick: toggleReview,
						disabled: busy,
					},
					reviewOpen
						? __( 'Hide merge review', 'wp-branches-for-post' )
						: __( 'Review changes', 'wp-branches-for-post' )
				),
				status.can_discard &&
					el(
						Button,
						{
							variant: 'tertiary',
							isDestructive: true,
							onClick: () => setConfirmAction( 'discard' ),
							disabled: busy,
						},
						__( 'Discard branch', 'wp-branches-for-post' )
					)
			),
			reviewPanel
		);
	}

	const confirmation =
		confirmAction &&
		el(
			Modal,
			{
				title:
					confirmAction === 'force'
						? __( 'Force merge conflicts?', 'wp-branches-for-post' )
						: __( 'Discard this branch?', 'wp-branches-for-post' ),
				onRequestClose: () => setConfirmAction( null ),
			},
			el(
				'p',
				null,
				confirmAction === 'force'
					? __(
							'Force merge will prefer branch values for the listed conflicts. Non-conflicting newer work on the original is still preserved.',
							'wp-branches-for-post'
						)
					: __(
							'The branch will be moved to Trash. The public original will not be changed.',
							'wp-branches-for-post'
						)
			),
			el(
				'div',
				{ className: 'wbfp-confirm-actions' },
				el(
					Button,
					{
						variant: 'secondary',
						onClick: () => setConfirmAction( null ),
					},
					__( 'Cancel', 'wp-branches-for-post' )
				),
				el(
					Button,
					{
						variant: 'primary',
						isDestructive: true,
						onClick: () => {
							const action = confirmAction;
							setConfirmAction( null );
							if ( action === 'force' ) {
								mergeBranch( true );
							} else {
								discardBranch();
							}
						},
					},
					confirmAction === 'force'
						? __( 'Force merge', 'wp-branches-for-post' )
						: __( 'Move to Trash', 'wp-branches-for-post' )
				)
			)
		);

	const selectiveModal =
		selectiveConfirm &&
		el(
			Modal,
			{
				title: __(
					'Confirm selected conflict values',
					'wp-branches-for-post'
				),
				onRequestClose: () => setSelectiveConfirm( false ),
			},
			el(
				'p',
				null,
				__(
					'The selected values will replace those conflicts. Other independent edits remain preserved.',
					'wp-branches-for-post'
				)
			),
			el(
				'div',
				{ className: 'wbfp-confirm-actions' },
				el(
					Button,
					{
						variant: 'secondary',
						onClick: () => setSelectiveConfirm( false ),
					},
					__( 'Cancel', 'wp-branches-for-post' )
				),
				el(
					Button,
					{
						variant: 'primary',
						onClick: () => {
							setSelectiveConfirm( false );
							mergeBranch(
								false,
								workflow?.requires_approval
									? workflow?.proposed_resolutions || {}
									: conflictChoices
							);
						},
					},
					__( 'Merge selected values', 'wp-branches-for-post' )
				)
			)
		);

	return el(
		PluginDocumentSettingPanel,
		{
			name: 'wbfp-branch',
			title: __( 'Post Branch', 'wp-branches-for-post' ),
		},
		error &&
			el(
				Notice,
				{ status: 'error', onRemove: () => setError( '' ) },
				error
			),
		content,
		confirmation,
		selectiveModal
	);
}

registerPlugin( 'wp-branches-for-post', { render: BranchPanel } );
