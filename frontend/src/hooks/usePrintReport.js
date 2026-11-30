import { useCallback } from '@wordpress/element';

const PRINT_CONTENT_WIDTH = 768;

const waitForChartsToCatchUp = ( wrappers, onSettled, framesLeft = 40 ) => {
	if ( ! wrappers.length ) {
		onSettled();
		return;
	}
	const check = ( remaining ) => {
		const caughtUp = wrappers.every( ( wrapper ) => {
			const surface = wrapper.querySelector( '.recharts-surface' );
			if ( ! surface ) {
				return true;
			}
			const wrapperWidth = wrapper.getBoundingClientRect().width;
			const surfaceWidth = surface.getBoundingClientRect().width;
			return Math.abs( wrapperWidth - surfaceWidth ) < 1;
		} );
		if ( caughtUp || remaining <= 0 ) {
			onSettled();
		} else {
			requestAnimationFrame( () => check( remaining - 1 ) );
		}
	};
	requestAnimationFrame( () => check( framesLeft ) );
};

/**
 * Print CSS for the plugin content. This MUST be injected into the same DOM tree
 * as the report — the pages mount in a Shadow DOM, and styles placed in
 * `document.head` cannot cross the shadow boundary, so anything here would be a
 * no-op if injected at the document level. Targets recharts' global classes
 * (not hashed by CSS Modules) plus the printable region via `printClass`.
 *
 * @param {string} printClass root class of the printable region.
 * @return {string} the print stylesheet text.
 */
const contentStyles = ( printClass ) => `
@media print {
	${ printClass ? `.${ printClass } { margin: 0 !important; }` : '' }

	${
		printClass
			? `.${ printClass } .tm-print-card {
		break-inside: avoid;
		page-break-inside: avoid;
	}`
			: ''
	}

	.recharts-wrapper,
	.recharts-surface {
		width: 100% !important;
	}

	/* Axis labels are ~10px on screen; keep them legible in the PDF. */
	.recharts-cartesian-axis-tick text {
		font-size: 11px !important;
		fill: var( --tmc-color-text-primary ) !important;
	}

	/* Preserve card fills, gauge gradients and badge colours in the PDF. */
	* {
		-webkit-print-color-adjust: exact !important;
		print-color-adjust: exact !important;
	}
}
`;

/**
 * Print CSS for the wp-admin chrome. These elements live in the light DOM, so
 * this belongs in `document.head`. Hides the admin menu / toolbar / footer so
 * only the plugin report prints, and drops the default content offsets.
 */
const CHROME_STYLES = `
@media print {
	#adminmenumain,
	#adminmenuback,
	#adminmenuwrap,
	#wpadminbar,
	#wpfooter,
	#screen-meta,
	#screen-meta-links,
	.update-nag,
	.notice,
	.wp-header-end {
		display: none !important;
	}

	html.wp-toolbar {
		padding-top: 0 !important;
	}

	#wpcontent,
	#wpbody,
	#wpbody-content,
	/* WP core wraps the plugin page in .wrap (margin: 10px 20px 0 2px); its
	   20px right / 2px left margins inset the report from the page edges. */
	.wrap {
		margin: 0 !important;
		padding: 0 !important;
	}

	/* Paper, not a theme surface: this sheet styles the main document, which
	   sits outside the token scope (:host and the two mount roots). */
	html,
	body {
		background: white !important;
	}

	body {
		-webkit-print-color-adjust: exact !important;
		print-color-adjust: exact !important;
	}
}
`;

/**
 * Returns a `print(event)` click handler that injects print-only styles, opens
 * the browser print dialog, and removes the styles once printing finishes.
 *
 * The pages render inside a Shadow DOM, so the content styles are appended to
 * the shadow root that owns the clicked button (resolved via
 * `event.currentTarget.getRootNode()`), while the wp-admin chrome styles go in
 * `document.head`. Used by the page header print action.
 *
 * @param {string} printClass root class of the printable region.
 * @return {Function} print handler, invoked with the button's click event.
 */
export const usePrintReport = ( printClass ) =>
	useCallback(
		( event ) => {
			// The button lives in the page's shadow root; its root node is where
			// the content styles must go. Fall back to the document for any
			// light-DOM caller.
			const root = event?.currentTarget?.getRootNode?.() ?? document;
			const contentTarget = root === document ? document.head : root;

			const contentEl = document.createElement( 'style' );
			contentEl.textContent = contentStyles( printClass );
			contentTarget.appendChild( contentEl );

			const chromeEl = document.createElement( 'style' );
			chromeEl.textContent = CHROME_STYLES;
			document.head.appendChild( chromeEl );

			const printTarget = printClass
				? root.querySelector?.( `.${ printClass }` ) ??
				  ( root === document
						? document.querySelector( `.${ printClass }` )
						: null )
				: null;
			const previousWidth = printTarget?.style.width ?? '';
			if ( printTarget ) {
				printTarget.style.width = `${ PRINT_CONTENT_WIDTH }px`;
			}

			const runPrint = () => {
				const cleanup = () => {
					contentEl.remove();
					chromeEl.remove();
					if ( printTarget ) {
						printTarget.style.width = previousWidth;
					}
					window.removeEventListener( 'afterprint', cleanup );
				};
				window.addEventListener( 'afterprint', cleanup );

				window.print();
			};

			if ( printTarget ) {
				const chartWrappers = Array.from(
					printTarget.querySelectorAll( '.recharts-wrapper' )
				);
				waitForChartsToCatchUp( chartWrappers, runPrint );
			} else {
				runPrint();
			}
		},
		[ printClass ]
	);
