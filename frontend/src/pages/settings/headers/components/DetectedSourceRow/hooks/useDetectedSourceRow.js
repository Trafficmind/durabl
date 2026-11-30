import { __, _n, sprintf } from 'lib/i18n';
import {
	SLOT,
	STATUS_ACTIONS,
	SourceActions,
	changesPolicy,
	joinPages,
	pageList,
	withSlot,
} from '../../../learning';

// What each action's button says, and its accessible name with the source and
// the CSP row it is reported under.
const ACTION_TEXT = {
	[ SourceActions.ALLOW ]: {
		label: () => __( 'Allow' ),
		ariaLabel: ( source, directive ) =>
			sprintf(
				/* translators: 1: a detected source, e.g. https://cdn.example.com, 2: a CSP directive, e.g. script-src */
				__( 'Allow %1$s in %2$s' ),
				source,
				directive
			),
	},
	[ SourceActions.DISMISS ]: {
		label: () => __( 'Dismiss' ),
		ariaLabel: ( source, directive ) =>
			sprintf(
				/* translators: 1: a detected source, e.g. https://cdn.example.com, 2: a CSP directive, e.g. script-src */
				__( 'Dismiss %1$s in %2$s' ),
				source,
				directive
			),
	},
};

// The look of each action's button (Settings design, Detected sources).
const ACTION_VARIANT = {
	[ SourceActions.ALLOW ]: 'subtle',
	[ SourceActions.DISMISS ]: 'secondary',
};

/**
 * One detected source's row in the "Detected sources" panel: its address, the
 * first pages it was reported on with an "others" link to its own screen, and
 * the actions its status offers. What changes the saved CSP policy waits while
 * the CSP form holds an edit.
 *
 * @param {Object}   props
 * @param {Object}   props.source    `{ id, source, status, sensitive, pages, page_count }`
 * @param {string}   props.directive the CSP row it is listed under
 * @param {boolean}  props.dirty     whether the CSP form holds an edit
 * @param {boolean}  props.busy      whether an action is in flight
 * @param {Function} props.onAction  `( action, source )`
 * @param {Function} props.onOpen    opens the source's screen, by id
 */
export const useDetectedSourceRow = ( {
	source,
	directive,
	dirty,
	busy,
	onAction,
	onOpen,
} ) => {
	const { shown, others } = pageList( source.pages, source.page_count );
	const listed = joinPages( shown );
	const othersText = others
		? sprintf(
				/* translators: %d: how many more pages a source was reported on. */
				_n( '%d other', '%d others', others ),
				others
		  )
		: null;

	return {
		pages: others
			? withSlot(
					sprintf(
						/* translators: 1: the first pages a source was reported on, 2: a link to the others, e.g. "37 others" */
						__( '%1$s and %2$s' ),
						listed,
						SLOT
					),
					null
			  )
			: [ listed ],
		others: othersText,
		// The link's accessible name: its text, then the source and the CSP
		// row whose pages it opens.
		othersLabel: othersText
			? sprintf(
					/* translators: 1: the link's text, e.g. "37 others", 2: a detected source, e.g. https://cdn.example.com, 3: a CSP directive, e.g. script-src */
					__( '%1$s: more pages for %2$s in %3$s' ),
					othersText,
					source.source,
					directive
			  )
			: null,
		onOthers: () => onOpen( source.id ),
		actions: ( STATUS_ACTIONS[ source.status ] ?? [] ).map(
			( action ) => ( {
				action,
				label: ACTION_TEXT[ action ].label(),
				ariaLabel: ACTION_TEXT[ action ].ariaLabel(
					source.source,
					directive
				),
				variant: ACTION_VARIANT[ action ],
				disabled:
					busy || ( dirty && changesPolicy( action, source.status ) ),
				onClick: () => onAction( action, source ),
			} )
		),
	};
};
