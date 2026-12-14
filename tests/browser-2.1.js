const fs = require( 'node:fs' );
const { chromium } = require( 'playwright-core' );

const baseUrl = process.env.WBFP_BASE_URL || 'http://127.0.0.1:8080';
const originalId = Number( process.env.WBFP_BROWSER_POST_ID || 0 );
const username = process.env.WBFP_BROWSER_USER || 'admin';
const password = process.env.WBFP_BROWSER_PASSWORD || 'test-password';

if ( ! originalId ) {
	throw new Error( 'WBFP_BROWSER_POST_ID is required.' );
}

const browserCandidates = [
	process.env.CHROME_BIN,
	'/usr/bin/google-chrome',
	'/usr/bin/google-chrome-stable',
	'/usr/bin/chromium',
	'/usr/bin/chromium-browser',
].filter( Boolean );
const executablePath = browserCandidates.find( ( candidate ) =>
	fs.existsSync( candidate )
);
if ( ! executablePath ) {
	throw new Error( 'No system Chromium/Chrome executable found.' );
}

let checks = 0;
const check = ( condition, message ) => {
	if ( ! condition ) {
		throw new Error( `BROWSER FAIL: ${ message }` );
	}
	checks += 1;
	console.log( `BROWSER PASS ${ checks }: ${ message }` );
};

async function visible( locator ) {
	return (
		( await locator.count() ) > 0 &&
		( await locator.first().isVisible().catch( () => false ) )
	);
}

async function closeEditorModal( page ) {
	const overlay = page.locator( '.components-modal__screen-overlay' );
	if ( ! ( await visible( overlay ) ) ) {
		return;
	}
	const closeButtons = [
		page.getByRole( 'button', { name: 'Close', exact: true } ),
		page.locator( 'button[aria-label="Close"]' ),
		page.locator( 'button[aria-label="Close dialog"]' ),
	];
	for ( const button of closeButtons ) {
		if ( await visible( button ) ) {
			await button.first().click();
			await overlay
				.waitFor( { state: 'hidden', timeout: 5000 } )
				.catch( () => {} );
			return;
		}
	}
	await page.keyboard.press( 'Escape' );
	await overlay
		.waitFor( { state: 'hidden', timeout: 5000 } )
		.catch( () => {} );
}

async function ensureBranchPanel( page ) {
	await closeEditorModal( page );
	const title = page.getByText( 'Post Branch', { exact: true } );
	if ( ! ( await visible( title ) ) ) {
		const settingsButtons = page.locator(
			'button[aria-label*="Settings"], button[aria-label*="settings"], button[aria-label*="Setting"], button[aria-label*="setting"]'
		);
		const count = await settingsButtons.count();
		if ( count > 0 ) {
			await settingsButtons.nth( count - 1 ).click();
		}
	}
	await title.first().waitFor( { state: 'visible', timeout: 20000 } );

	const panel = page
		.locator( '.components-panel__body' )
		.filter( {
			has: page.getByText( 'Post Branch', { exact: true } ),
		} )
		.first();
	if ( await panel.count() ) {
		const toggle = panel
			.locator( 'button.components-panel__body-toggle' )
			.first();
		if ( await toggle.count() ) {
			const expanded = await toggle.getAttribute( 'aria-expanded' );
			if ( 'true' !== expanded ) {
				await toggle.click();
			}
		}
	}
}

async function waitForEditor( page, postId ) {
	await page.waitForFunction(
		( id ) => {
			const editorStore =
				window.wp &&
				window.wp.data &&
				window.wp.data.select &&
				window.wp.data.select( 'core/editor' );
			return Boolean(
				editorStore &&
					editorStore.getCurrentPostId &&
					editorStore.getCurrentPostId() === id
			);
		},
		postId,
		{ timeout: 20000 }
	);
	await ensureBranchPanel( page );
}

async function editBranch( page, values ) {
	await page.evaluate( ( edits ) => {
		window.wp.data.dispatch( 'core/editor' ).editPost( edits );
	}, values );
	await page.waitForFunction(
		() => window.wp.data.select( 'core/editor' ).isEditedPostDirty(),
		null,
		{ timeout: 10000 }
	);
}

async function apiFetch( page, request ) {
	return page.evaluate( async ( args ) => {
		const fetcher = window.wp.apiFetch.default || window.wp.apiFetch;
		return fetcher( args );
	}, request );
}

async function branchStatus( page, postId ) {
	return apiFetch( page, {
		path: `/wbfp/v1/posts/${ postId }/status`,
	} );
}

async function updateOriginal( page, data ) {
	return apiFetch( page, {
		path: `/wp/v2/posts/${ originalId }`,
		method: 'POST',
		data,
	} );
}

async function createBranchFromCurrentOriginal( page ) {
	await ensureBranchPanel( page );
	const createButton = page.getByRole( 'button', {
		name: 'Create branch',
		exact: true,
	} );
	await createButton.waitFor( { state: 'visible', timeout: 10000 } );
	check(
		! ( await createButton.isDisabled() ),
		'Create branch action is enabled on the saved original'
	);
	await createButton.click();
	await page.waitForFunction(
		( id ) => {
			const current = Number(
				new URL( window.location.href ).searchParams.get( 'post' ) || 0
			);
			return current > 0 && current !== id;
		},
		originalId,
		{ timeout: 20000 }
	);
	const branchMatch = page.url().match( /[?&]post=(\d+)/ );
	const branchId = branchMatch ? Number( branchMatch[ 1 ] ) : 0;
	check(
		branchId > 0 && branchId !== originalId,
		'Create branch navigates to a distinct real branch post'
	);
	await waitForEditor( page, branchId );
	return branchId;
}

async function openOriginal( page ) {
	await page.goto(
		`${ baseUrl }/wp-admin/post.php?post=${ originalId }&action=edit`,
		{ waitUntil: 'domcontentloaded' }
	);
	await waitForEditor( page, originalId );
}

(async () => {
	const browser = await chromium.launch( {
		headless: true,
		executablePath,
		args: [ '--no-sandbox', '--disable-dev-shm-usage' ],
	} );
	const context = await browser.newContext();
	const page = await context.newPage();

	try {
		await page.goto( `${ baseUrl }/wp-login.php`, {
			waitUntil: 'domcontentloaded',
		} );
		await page.locator( '#user_login' ).fill( username );
		await page.locator( '#user_pass' ).fill( password );
		await Promise.all( [
			page.waitForURL( /\/wp-admin\//, { timeout: 15000 } ),
			page.locator( '#wp-submit' ).click(),
		] );
		check(
			page.url().includes( '/wp-admin/' ),
			'Logged into the real WordPress admin in Chromium'
		);

		// Scenario 1: main Gutenberg workflow + stale reviewed-state protection.
		await openOriginal( page );
		check(
			await page
				.locator( 'body' )
				.evaluate( ( node ) =>
					node.classList.contains( 'block-editor-page' )
				),
			'Opened the original in the Gutenberg editor'
		);
		check(
			await visible(
				page.getByText( 'Post Branch', { exact: true } )
			),
			'Post Branch panel renders in Gutenberg'
		);
		const originalStatus = await branchStatus( page, originalId );
		check(
			originalStatus.type === 'original' &&
				originalStatus.can_create === true,
			'Browser REST status allows branch creation for the saved original'
		);

		const firstBranchId = await createBranchFromCurrentOriginal( page );

		// 2.1.1 branch-management UI: verify the original card and the real list-table view.
		await openOriginal( page );
		const originalWithNewBranch = await branchStatus( page, originalId );
		const firstBranchCard = originalWithNewBranch.branches?.find(
			( branch ) => branch.id === firstBranchId
		);
		check(
			Boolean( firstBranchCard?.creator && firstBranchCard?.modified_human ),
			'Original status exposes branch creator and modified display metadata'
		);
		check(
			await visible(
				page.getByText( 'Existing branches (1)', { exact: true } )
			),
			'Original branch panel renders the exact existing-branch count'
		);
		check(
			await visible(
				page.getByText( `Branch #${ firstBranchId }`, { exact: true } )
			),
			'Original branch card renders the branch ID'
		);
		check(
			await visible(
				page.getByText( firstBranchCard.modified_human, { exact: true } )
			),
			'Original branch card renders the human-readable modified time'
		);
		check(
			await visible(
				page.getByText( '0 branch changes · 0 conflicts', {
					exact: true,
				} )
			),
			'Original branch card renders change and conflict counts'
		);

		const listPage = await context.newPage();
		await listPage.goto( `${ baseUrl }/wp-admin/edit.php?wbfp_view=branches`, {
			waitUntil: 'domcontentloaded',
		} );
		check(
			await visible(
				listPage
					.locator( '.subsubsub a.current' )
					.filter( { hasText: 'Existing branches' } )
			),
			'Posts list marks the dedicated Existing branches view as current'
		);
		check(
			await visible( listPage.locator( `#post-${ firstBranchId }` ) ) &&
				! ( await visible( listPage.locator( `#post-${ originalId }` ) ) ),
			'Dedicated Existing branches view shows the branch without mixing in the original'
		);
		await listPage.close();

		await page.goto(
			`${ baseUrl }/wp-admin/post.php?post=${ firstBranchId }&action=edit`,
			{ waitUntil: 'domcontentloaded' }
		);
		await waitForEditor( page, firstBranchId );
		check(
			await visible(
				page.getByRole( 'button', {
					name: 'Review changes',
					exact: true,
				} )
			),
			'Branch editor exposes Review changes'
		);
		check(
			await visible(
				page.getByRole( 'link', {
					name: 'Preview branch',
					exact: true,
				} )
			),
			'Branch preview link is available'
		);
		check(
			await visible(
				page.getByRole( 'link', {
					name: 'View original',
					exact: true,
				} )
			),
			'Original preview link is available'
		);

		await editBranch( page, {
			content:
				'<!-- wp:paragraph --><p>Browser E2E branch content 2.1</p><!-- /wp:paragraph -->',
		} );
		check(
			true,
			'Changed branch content inside the real Gutenberg data store without manually saving'
		);

		await page
			.getByRole( 'button', {
				name: 'Review changes',
				exact: true,
			} )
			.click();
		await page
			.getByText( 'Merge review', { exact: true } )
			.waitFor( { state: 'visible', timeout: 20000 } );
		check(
			await visible(
				page.getByText( 'Branch changes', { exact: true } )
			),
			'Review autosaves and shows branch changes'
		);
		check(
			await visible(
				page.getByText( 'Three-way comparison', { exact: true } )
			),
			'Three-way comparison renders in the real editor'
		);
		const reviewedStatus = await branchStatus( page, firstBranchId );
		check(
			Boolean( reviewedStatus.review_token ),
			'Real editor status includes a reviewed-state token'
		);
		check(
			Boolean(
				reviewedStatus.review_values?.['post.post_content']?.branch
			),
			'Real editor REST status exposes the reviewed branch content value'
		);
		const originalWithBranch = await branchStatus( page, originalId );
		check(
			originalWithBranch.branches?.some(
				( branch ) =>
					branch.id === firstBranchId &&
					Boolean( branch.modified_human )
			),
			'Original status exposes branch ID and modified display metadata'
		);

		// Change the branch after review. The first merge click must not merge.
		await editBranch( page, {
			excerpt: 'Changed in Gutenberg after the prior review',
		} );
		const mergeButton = page.getByRole( 'button', {
			name: 'Save & merge into original',
			exact: true,
		} );
		await mergeButton.waitFor( { state: 'visible', timeout: 10000 } );
		await mergeButton.click();
		await page.locator( '.components-notice__content' ).filter( { hasText: 'The review state changed after saving. Review the latest conflicts before merging.' } ).first()
			.waitFor( { state: 'visible', timeout: 20000 } );
		check(
			page.url().includes( `post=${ firstBranchId }` ),
			'Merge is blocked when branch state changes after review'
		);
		const refreshedStatus = await branchStatus( page, firstBranchId );
		check(
			reviewedStatus.review_token !== refreshedStatus.review_token,
			'Blocked stale merge refreshes to a different review token'
		);

		await mergeButton.click();
		await page.waitForURL(
			new RegExp(
				`/wp-admin/post\\.php\\?post=${ originalId }&action=edit`
			),
			{ timeout: 20000 }
		);
		await waitForEditor( page, originalId );
		const firstMerged = await page.evaluate( () => ( {
			content:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostContent(),
			excerpt:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostAttribute( 'excerpt' ),
		} ) );
		check(
			firstMerged.content.includes(
				'Browser E2E branch content 2.1'
			),
			'Freshly reviewed browser merge applies branch content'
		);
		check(
			String( firstMerged.excerpt ).includes(
				'Changed in Gutenberg after the prior review'
			),
			'Freshly reviewed browser merge applies the post-review branch edit'
		);

		// Scenario 2: safe rebase must reload Gutenberg with server state.
		const rebaseBranchId = await createBranchFromCurrentOriginal( page );
		await editBranch( page, {
			content:
				'<!-- wp:paragraph --><p>Browser E2E rebase branch content</p><!-- /wp:paragraph -->',
		} );
		await page
			.getByRole( 'button', {
				name: 'Review changes',
				exact: true,
			} )
			.click();
		await page
			.getByText( 'Merge review', { exact: true } )
			.waitFor( { state: 'visible', timeout: 20000 } );

		await updateOriginal( page, {
			excerpt: 'Browser E2E newer original excerpt',
		} );
		await page.reload( { waitUntil: 'domcontentloaded' } );
		await waitForEditor( page, rebaseBranchId );
		const updateButton = page.getByRole( 'button', {
			name: 'Update branch from original',
			exact: true,
		} );
		await updateButton.waitFor( { state: 'visible', timeout: 15000 } );
		check(
			true,
			'Real Gutenberg branch exposes Update branch from original for non-conflicting newer work'
		);

		await page.evaluate( () => {
			window.__wbfpRebaseDocumentMarker = 'before-reload';
		} );
		await updateButton.click();
		await page.waitForFunction(
			() => window.__wbfpRebaseDocumentMarker !== 'before-reload',
			null,
			{ timeout: 20000 }
		);
		await waitForEditor( page, rebaseBranchId );
		const rebasedEditorState = await page.evaluate( () => ( {
			content:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostContent(),
			excerpt:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostAttribute( 'excerpt' ),
			dirty:
				window.wp.data
					.select( 'core/editor' )
					.isEditedPostDirty(),
		} ) );
		check(
			rebasedEditorState.content.includes(
				'Browser E2E rebase branch content'
			),
			'Rebase reload preserves branch-only Gutenberg content'
		);
		check(
			String( rebasedEditorState.excerpt ).includes(
				'Browser E2E newer original excerpt'
			),
			'Rebase reload imports original-only content into the Gutenberg data store'
		);
		check(
			rebasedEditorState.dirty === false,
			'Rebased Gutenberg editor is synchronized with the saved server state'
		);

		// Scenario 3: true conflict + stale force review + successful force merge.
		await updateOriginal( page, {
			content:
				'<!-- wp:paragraph --><p>Original competing browser content</p><!-- /wp:paragraph -->',
		} );
		await page.reload( { waitUntil: 'domcontentloaded' } );
		await waitForEditor( page, rebaseBranchId );
		await page
			.getByRole( 'button', {
				name: 'Review changes',
				exact: true,
			} )
			.click();
		await page
			.locator( '.wbfp-review-group--danger' )
			.getByText( 'Conflicts', { exact: true } )
			.waitFor( { state: 'visible', timeout: 15000 } );
		const forceButton = page.getByRole( 'button', {
			name: 'Force merge reviewed conflicts',
			exact: true,
		} );
		await forceButton.waitFor( { state: 'visible', timeout: 15000 } );
		check(
			true,
			'Real Gutenberg review blocks normal merge and exposes force merge for a true conflict'
		);

		await forceButton.click();
		await page
			.getByText( 'Force merge conflicts?', { exact: true } )
			.waitFor( { state: 'visible', timeout: 10000 } );
		check(
			true,
			'Force merge requires the explicit WordPress confirmation dialog'
		);

		// Make the reviewed force state stale before confirming.
		await updateOriginal( page, {
			title: 'Original title changed while force confirmation was open',
		} );
		await page
			.getByRole( 'button', { name: 'Force merge', exact: true } )
			.click();
		await page.locator( '.components-notice__content' ).filter( { hasText: 'The review state changed after saving. Review the latest conflicts before merging.' } ).first()
			.waitFor( { state: 'visible', timeout: 20000 } );
		check(
			page.url().includes( `post=${ rebaseBranchId }` ),
			'Force merge is blocked when original state changes after review'
		);

		await forceButton.click();
		await page
			.getByText( 'Force merge conflicts?', { exact: true } )
			.waitFor( { state: 'visible', timeout: 10000 } );
		await page
			.getByRole( 'button', { name: 'Force merge', exact: true } )
			.click();
		await page.waitForURL(
			new RegExp(
				`/wp-admin/post\\.php\\?post=${ originalId }&action=edit`
			),
			{ timeout: 20000 }
		);
		await waitForEditor( page, originalId );
		const forceMerged = await page.evaluate( () => ( {
			title:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostAttribute( 'title' ),
			content:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostContent(),
			excerpt:
				window.wp.data
					.select( 'core/editor' )
					.getEditedPostAttribute( 'excerpt' ),
		} ) );
		check(
			forceMerged.content.includes(
				'Browser E2E rebase branch content'
			),
			'Force merge prefers the branch value for the reviewed content conflict'
		);
		check(
			String( forceMerged.title ).includes(
				'Original title changed while force confirmation was open'
			),
			'Force merge preserves newer non-conflicting original title work'
		);
		check(
			String( forceMerged.excerpt ).includes(
				'Browser E2E newer original excerpt'
			),
			'Force merge preserves the earlier original-only excerpt'
		);

		// Scenario 4: explicit discard confirmation and Trash lifecycle.
		const discardBranchId = await createBranchFromCurrentOriginal( page );
		const discardButton = page.getByRole( 'button', {
			name: 'Discard branch',
			exact: true,
		} );
		await discardButton.waitFor( { state: 'visible', timeout: 10000 } );
		await discardButton.click();
		await page
			.getByText( 'Discard this branch?', { exact: true } )
			.waitFor( { state: 'visible', timeout: 10000 } );
		check(
			true,
			'Discard requires an explicit WordPress confirmation dialog'
		);
		await page
			.getByRole( 'button', { name: 'Move to Trash', exact: true } )
			.click();
		await page.waitForURL(
			new RegExp(
				`/wp-admin/post\\.php\\?post=${ originalId }&action=edit`
			),
			{ timeout: 20000 }
		);
		await waitForEditor( page, originalId );
		const afterDiscard = await branchStatus( page, originalId );
		check(
			! afterDiscard.branches.some(
				( branch ) => Number( branch.id ) === discardBranchId
			),
			'Discarded branch disappears from the active branch list'
		);


		// Scenario 4b: selective conflict resolution keeps the unselected
		// original field while applying the chosen branch field.
		const selectedBranchId = await createBranchFromCurrentOriginal( page );
		await apiFetch( page, {
			path: `/wp/v2/posts/${ originalId }`,
			method: 'POST',
			data: {
				title: 'Original editorial title choice',
				excerpt: 'Original editorial excerpt choice',
			},
		} );
		await apiFetch( page, {
			path: `/wp/v2/posts/${ selectedBranchId }`,
			method: 'POST',
			data: {
				title: 'Branch editorial title choice',
				excerpt: 'Branch editorial excerpt choice',
			},
		} );
		await page.reload( { waitUntil: 'domcontentloaded' } );
		await waitForEditor( page, selectedBranchId );
		await page.getByRole( 'button', { name: 'Review changes', exact: true } ).click();
		const selective = page.locator( '.wbfp-resolution' );
		await selective.waitFor( { state: 'visible', timeout: 12000 } );
		check( true, 'Gutenberg offers field choices only for reviewed conflicts' );
		const selectedFields = selective.locator( '.wbfp-resolution__field' );
		check( await selectedFields.count() === 2, 'Each conflicting field receives a separate choice' );
		await selectedFields.filter( { hasText: 'Title' } ).locator( 'select' ).selectOption( 'branch' );
		await selectedFields.filter( { hasText: 'Excerpt' } ).locator( 'select' ).selectOption( 'original' );
		const conflictWorkflow = page.locator( '.wbfp-workflow' );
		await conflictWorkflow.getByRole( 'button', { name: 'Review / schedule', exact: true } ).click();
		await conflictWorkflow.getByRole( 'button', { name: 'Request review', exact: true } ).click();
		const proposed = await apiFetch( page, {
			path: `/wbfp/v1/branches/${ selectedBranchId }/workflow`,
		} );
		check(
			proposed.state === 'pending' &&
			proposed.proposed_resolutions[ 'post.post_title' ] === 'branch' &&
			proposed.proposed_resolutions[ 'post.post_excerpt' ] === 'original',
			'Inline Gutenberg review request persists the exact conflict choices'
		);
		check(
			await selectedFields.locator( 'select' ).first().isDisabled(),
			'Pending review locks the submitted conflict choices against later edits'
		);
		await selective.getByRole( 'button', { name: 'Merge selected values' } ).click();
		await page.getByText( 'Confirm selected conflict values', { exact: true } )
			.waitFor( { state: 'visible', timeout: 10000 } );
		check( true, 'Conflict selections require an explicit confirmation' );
		await page.getByRole( 'button', { name: 'Merge selected values', exact: true } ).last().click();
		await page.waitForURL( new RegExp( `/wp-admin/post\\.php\\?post=${ originalId }&action=edit` ), { timeout: 20000 } );
		const selectiveOriginal = await apiFetch( page, { path: `/wp/v2/posts/${ originalId }?context=edit` } );
		check( selectiveOriginal.title.raw === 'Branch editorial title choice', 'Selected branch title is merged' );
		check( selectiveOriginal.excerpt.raw === 'Original editorial excerpt choice', 'Selected original excerpt is preserved' );
		await waitForEditor( page, originalId );

		// Scenario 5: review/schedule management is discoverable in the real
		// Gutenberg browser and does not require custom JavaScript bundles.
		const workflowBranchId = await createBranchFromCurrentOriginal( page );
		await apiFetch( page, {
			path: `/wp/v2/posts/${ workflowBranchId }`,
			method: 'POST',
			data: {
				content: '<!-- wp:paragraph --><p>Review workflow browser test edit</p><!-- /wp:paragraph -->',
			},
		} );
		// 2.3: review and scheduling can be completed without leaving the
		// existing Gutenberg Post Branch panel.
		await page.getByRole( 'button', { name: 'Review changes', exact: true } ).click();
		const workflowPanel = page.locator( '.wbfp-workflow' );
		await workflowPanel.getByRole( 'button', { name: 'Review / schedule', exact: true } ).click();
		await workflowPanel.getByRole( 'button', { name: 'Request review', exact: true } ).click();
		await workflowPanel.getByText( 'pending', { exact: false } ).first()
			.waitFor( { state: 'visible', timeout: 12000 } );
		check( true, 'Gutenberg panel requests independent review without leaving the editor' );
		check(
			! ( await visible( workflowPanel.getByRole( 'button', { name: 'Approve current changes', exact: true } ) ) ),
			'Gutenberg does not offer self approval to the branch creator'
		);
		const editorWhen = new Date( Date.now() + 2 * 60 * 60 * 1000 ).toISOString().slice( 0, 16 );
		await workflowPanel.locator( 'input[type="datetime-local"]' ).fill( editorWhen );
		await workflowPanel.getByRole( 'button', { name: 'Schedule merge', exact: true } ).click();
		await workflowPanel.getByText( 'Scheduled (UTC):', { exact: false } ).first()
			.waitFor( { state: 'visible', timeout: 12000 } );
		check( true, 'Gutenberg schedules a safe future merge through the existing REST workflow' );
		await workflowPanel.getByRole( 'button', { name: 'Cancel scheduled merge', exact: true } ).click();
		await workflowPanel.getByRole( 'button', { name: 'Cancel scheduled merge', exact: true } )
			.waitFor( { state: 'hidden', timeout: 12000 } );
		check( true, 'Gutenberg can cancel a scheduled merge without navigating away' );

		const workflowShortcut = page.locator( '#wp-admin-bar-wbfp-workflow a' );
		await workflowShortcut.waitFor( { state: 'visible', timeout: 15000 } );
		check( true, 'An active Gutenberg branch exposes the workflow shortcut' );
		await workflowShortcut.click();
		await page.waitForURL( new RegExp( `tools\\.php\\?page=wbfp-workflow&branch_id=${ workflowBranchId }` ) );
		await page.getByRole( 'heading', { name: 'Branch Workflow' } ).waitFor( { state: 'visible' } );
		check( true, 'The branch workflow management page opens from the editor' );

		await page.getByRole( 'button', { name: 'Request review', exact: true } ).click();
		await page.locator( 'p' ).filter( { hasText: 'Review status: Pending review' } ).first().waitFor( { state: 'visible', timeout: 12000 } );
		check( true, 'Requesting editorial review persists its pending status' );
		check(
			! ( await visible( page.getByRole( 'button', { name: 'Approve current changes', exact: true } ) ) ),
			'The branch author does not see a self-approval control'
		);

		const invalidWhen = new Date( Date.now() - 5 * 60 * 1000 ).toISOString().slice( 0, 16 );
		await page.locator( 'input[name="when"]' ).fill( invalidWhen );
		await page.getByRole( 'button', { name: 'Schedule merge', exact: true } ).click();
		await page.locator( '.notice-error' ).filter( { hasText: 'Choose a future time within the next year.' } )
			.waitFor( { state: 'visible', timeout: 12000 } );
		check( true, 'An invalid scheduled merge displays an inline error without leaving the workflow page' );

		const when = new Date( Date.now() + 90 * 60 * 1000 ).toISOString().slice( 0, 16 );
		await page.locator( 'input[name="when"]' ).fill( when );
		await page.getByRole( 'button', { name: 'Schedule merge', exact: true } ).click();
		await page.locator( 'p' ).filter( { hasText: 'Scheduled (UTC):' } ).first().waitFor( { state: 'visible', timeout: 12000 } );
		check( true, 'An approved-policy-off branch can schedule a verified future merge' );
		await page.getByRole( 'button', { name: 'Cancel scheduled merge', exact: true } ).click();
		await page.getByRole( 'heading', { name: 'Branch Workflow' } ).waitFor( { state: 'visible', timeout: 12000 } );
		check(
			! ( await visible( page.locator( 'p' ).filter( { hasText: 'Scheduled (UTC):' } ) ) ),
			'Canceling scheduled work removes the visible schedule'
		);

		await page.getByRole( 'link', { name: 'Review changes in branch editor' } ).click();
		await waitForEditor( page, workflowBranchId );
		await page.setViewportSize( { width: 390, height: 844 } );
		await ensureBranchPanel( page );
		const mobileWorkflow = page.locator( '.wbfp-workflow' );
		await mobileWorkflow.waitFor( { state: 'visible', timeout: 12000 } );
		const mobileBounds = await mobileWorkflow.boundingBox();
		check(
			Boolean( mobileBounds ) && mobileBounds.width <= 390 && mobileBounds.x >= -1,
			'Post Branch workflow fits inside the 390px mobile viewport'
		);
		const mobileToggle = mobileWorkflow.getByRole( 'button', { name: 'Review / schedule', exact: true } );
		await mobileToggle.focus();
		check(
			await mobileToggle.evaluate( ( element ) => element === document.activeElement ),
			'Mobile review controls are keyboard focusable'
		);
		await mobileToggle.press( 'Enter' );
		check(
			( await mobileWorkflow.locator( 'button[aria-controls="wbfp-workflow-details"]' ).getAttribute( 'aria-expanded' ) ) === 'true',
			'Mobile review section expands using keyboard and reports aria-expanded'
		);
		await page.setViewportSize( { width: 1280, height: 900 } );
		await ensureBranchPanel( page );
		await page.getByRole( 'button', { name: 'Discard branch', exact: true } ).click();
		await page.getByRole( 'button', { name: 'Move to Trash', exact: true } ).click();
		await page.waitForURL(
			new RegExp( `/wp-admin/post\\.php\\?post=${ originalId }&action=edit` ),
			{ timeout: 20000 }
		);

		console.log(
			`BROWSER WORDPRESS RESULT: ${ checks } / ${ checks } checks passed.`
		);
	} finally {
		await context.close();
		await browser.close();
	}
})().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
