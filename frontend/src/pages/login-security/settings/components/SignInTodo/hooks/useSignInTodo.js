import { useId } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';

import { useLoginSecurityTodoQuery } from '../../../hooks/useLoginSecuritySettingsApi';
import { useSettingsDraft } from '../../../SettingsDraft';
import { useLoginSecurityTabs } from '../../../../tabs';
import { REMINDERS_ANCHOR } from '../../GeneralSettingsCard/anchor';

export const Priorities = { HIGH: 'high', MEDIUM: 'medium', TODO: 'todo' };

// What a draft-editing task does, named in its row's accessible name. The row
// itself shows only a chevron.
const ACTION_LABELS = {
	enable: __( 'Turn on' ),
	enforce: __( 'Enforce' ),
	fix: __( 'Fix' ),
};

// What the row shows in place of the chevron once its change is in the draft,
// waiting for the Settings tab's Save.
const STAGED_LABEL = __( 'Save to apply' );

// A row's accessible name, translated unconditionally and picked afterwards, so
// the extractor sees both literals.
const ACTION_NAME =
	/* translators: 1: the action (Enforce, Fix…), 2: the task it belongs to */
	__( '%1$s: %2$s' );
const OPEN_NAME =
	/* translators: %s: the task that leads to another tab or card */
	__( 'Open: %s' );

// How each draft-editing action is applied, and whether the draft already holds
// it. A reminder is not a draft change: it emails real accounts at once, so its
// task leads to the General card's reminder controls instead (`focusReminders`).
const DRAFT_ACTIONS = {
	enable: {
		apply: ( draft ) => draft.setEnabled( 'twoFactor', true ),
		staged: ( values ) => true === values.twoFactorEnabled,
	},
	enforce: {
		apply: ( draft, target ) =>
			draft.setRolePolicy( 'twoFactor', target, 'required' ),
		staged: ( values, target ) =>
			'required' === values.twoFactor?.roles?.[ target ],
	},
	fix: {
		apply: ( draft ) =>
			draft.updateMethod( 'twoFactor', { xmlrpcRequires2fa: true } ),
		staged: ( values ) => true === values.twoFactor?.xmlrpcRequires2fa,
	},
};

/**
 * Brings the General card's "Setup reminders" controls into view and moves the
 * focus to the first one that takes it (the role select), so the operator
 * picks the role and presses Send there. The page renders inside a shadow root,
 * which a `document` lookup cannot reach, so the controls are found through the
 * root of the row that was pressed.
 *
 * @param {?Element} origin the pressed row
 */
const focusReminders = ( origin ) => {
	const node = origin?.getRootNode?.().getElementById?.( REMINDERS_ANCHOR );
	if ( ! node ) {
		return;
	}
	node.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	const field = node.querySelector(
		'button:not(:disabled), input:not(:disabled)'
	);
	if ( field ) {
		field.focus( { preventScroll: true } );
		return;
	}
	if ( ! node.hasAttribute( 'tabindex' ) ) {
		node.tabIndex = -1;
	}
	node.focus( { preventScroll: true } );
};

/**
 * A task as the card draws it. Each row is one button: `open` and `reminders`
 * lead somewhere (a tab, the General card's reminder controls) and the three
 * draft actions edit the draft. A row is not a button at all when it leads to a
 * tab this screen does not have, and is inert while the draft cannot take its
 * change or once the draft already holds it.
 *
 * @param {Object}   task             the checklist's task
 * @param {Object}   context
 * @param {?Object}  context.values   the Settings draft's values, once read
 * @param {boolean}  context.editable whether the draft takes an edit now
 * @param {Function} context.hasTab   whether this screen has a tab
 * @param {string}   context.idBase   a prefix unique to this card, for the ids
 * @return {Object} the row's view
 */
const toView = ( task, { values, editable, hasTab, idBase } ) => {
	const type = task.action?.type;
	const target = task.action?.target ?? null;
	const draftAction = DRAFT_ACTIONS[ type ];
	const staged = Boolean( values && draftAction?.staged( values, target ) );
	const goTo = 'open' === type ? target : undefined;
	const leads = 'reminders' === type || ( Boolean( goTo ) && hasTab( goTo ) );
	const priorityId = `${ idBase }-${ task.key }-priority`;
	const descriptionId = `${ idBase }-${ task.key }-description`;

	return {
		key: task.key,
		priority: task.priority,
		title: task.title,
		description: task.description,
		type,
		target,
		goTo,
		staged,
		clickable: leads || Boolean( draftAction ),
		disabled: Boolean( draftAction ) && ( ! editable || staged ),
		// Shown where the chevron is, once the draft holds the change.
		stagedLabel: staged ? STAGED_LABEL : null,
		// A bare "Enforce" or chevron says nothing about which task it belongs to.
		ariaLabel: draftAction
			? sprintf(
					ACTION_NAME,
					staged ? STAGED_LABEL : ACTION_LABELS[ type ],
					task.title
			  )
			: sprintf( OPEN_NAME, task.title ),
		// The row's name replaces its content for assistive technology, so the
		// priority and the description are read as its description instead.
		priorityId,
		descriptionId,
		describedBy: task.description
			? `${ priorityId } ${ descriptionId }`
			: priorityId,
	};
};

/**
 * State of the To do card: the open tasks, the done count and the click handler.
 * `enable`, `enforce` and `fix` edit the Settings draft — the change shows in the
 * cards below and is stored by the Settings tab's Save, like any other edit —
 * `open` goes to its tab, and `reminders` leads to the General card's reminder
 * controls rather than emailing anyone from a chevron.
 */
export const useSignInTodo = () => {
	const { data, isLoading, isError } = useLoginSecurityTodoQuery();
	const { hasTab, goToTab } = useLoginSecurityTabs();
	const settings = useSettingsDraft();
	const idBase = useId();
	const done = data?.done ?? 0;
	const total = data?.total ?? 0;
	const editable = Boolean( settings?.ready && ! settings.isSaving );

	return {
		isLoading,
		// Only a read that answered says anything about the tasks: without it
		// "0 of 0 done" and "No open tasks" would claim a checklist nobody read.
		hasData: !! data,
		// A failed refetch keeps the last good answer, so only a failure with
		// nothing to show is unavailable.
		unavailable: isError && ! data,
		tasks: ( data?.tasks ?? [] ).map( ( task ) =>
			toView( task, {
				values: settings?.draft,
				editable,
				hasTab,
				idBase,
			} )
		),
		done,
		total,
		percent: total ? ( done / total ) * 100 : 0,
		/**
		 * @param {Object} task  a row's view
		 * @param {Event}  event the row's click
		 */
		handleAction: ( task, event ) => {
			if ( ! task.clickable || task.disabled ) {
				return;
			}
			if ( task.goTo ) {
				goToTab( task.goTo );
				return;
			}
			if ( 'reminders' === task.type ) {
				focusReminders( event?.currentTarget );
				return;
			}
			DRAFT_ACTIONS[ task.type ]?.apply( settings, task.target );
		},
	};
};
