import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { CheckIcon, ChevronRightIcon } from 'assets/icons';
import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import {
	clickableRowProps,
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../lib/rowClick';
import { StepControls, StepStatuses } from '../../setupChecklist';
import { useSetupChecklist } from './hooks/useSetupChecklist';
import styles from './styles.module.css';

const STATUS = {
	[ StepStatuses.DONE ]: { className: styles.done, label: __( 'Done' ) },
	[ StepStatuses.TODO ]: { className: styles.todo, label: __( 'Not done' ) },
	[ StepStatuses.UNKNOWN ]: {
		className: styles.todo,
		label: __( 'Not checked yet' ),
	},
};

const StatusMark = ( { step } ) => {
	const status = STATUS[ step.status ];
	return (
		<span
			role="img"
			aria-label={ status.label }
			className={ classNames( styles.mark, status.className ) }
		>
			{ StepStatuses.DONE === step.status && (
				<CheckIcon width={ 12 } height={ 12 } strokeWidth={ 2.5 } />
			) }
		</span>
	);
};

// A row leads where its chevron does: a click anywhere on it opens the step's
// tab or page, except on a control of its own (the chevron, a switch), which
// does its own thing. The keyboard reaches the same through the chevron.
const openStep = ( step ) => {
	if ( step.onClick ) {
		step.onClick();
		return;
	}
	window.location.assign( step.href );
};

// Only a row that ends with a chevron leads anywhere.
const leads = ( step ) =>
	StepControls.CHEVRON_BUTTON === step.control ||
	StepControls.CHEVRON_LINK === step.control;

const switchAction = ( step ) =>
	StepControls.TOGGLE === step.control && ! step.toggle.disabled
		? step.toggle.onClick
		: undefined;

const rowProps = ( step ) => {
	if ( leads( step ) ) {
		return {
			onClick: rowClickHandler( () => openStep( step ) ),
			onMouseDown: keepWordsUnselected,
		};
	}
	return clickableRowProps( switchAction( step ) );
};

// The id of a step's title, which its switch is named by.
const titleId = ( step ) => `tm-setup-step-${ step.key }`;

// The control each step's row ends with (`stepControl()`): a chevron named by
// where it leads (`chevronLabel`), to its Settings tab or its page, or the
// switch that does and undoes the step (the IP reputation consent).
const CONTROL = {
	[ StepControls.NONE ]: () => null,
	[ StepControls.CHEVRON_BUTTON ]: ( step ) => (
		<button
			ref={ step.chevronRef }
			type="button"
			className={ styles.chevron }
			aria-label={ step.chevronLabel }
			onClick={ step.onClick }
		>
			<ChevronRightIcon size={ 20 } />
		</button>
	),
	[ StepControls.CHEVRON_LINK ]: ( step ) => (
		<a
			ref={ step.chevronRef }
			href={ step.href }
			className={ styles.chevron }
			aria-label={ step.chevronLabel }
		>
			<ChevronRightIcon size={ 20 } />
		</a>
	),
	[ StepControls.TOGGLE ]: ( step ) => <Toggle { ...step.toggle } />,
};

/**
 * Settings → General's Getting started checklist (Settings design, Figma
 * 11057:272157): the essential steps, how far the site is secured, and a way
 * to each step.
 *
 * @param {Object}   props
 * @param {Function} props.onOpenTab opens a Settings tab
 */
export const SetupChecklist = ( { onOpenTab } ) => {
	const { done, total, percent, rows, status } = useSetupChecklist( {
		onOpenTab,
	} );

	return (
		<PageCard
			title={ __( 'Getting started' ) }
			subtitle={ __(
				'Complete the recommended steps to protect your WordPress site'
			) }
			headClassName={ styles.head }
			subtitleClassName={ styles.subtitle }
			actions={
				<span className={ styles.percent }>
					{ sprintf(
						/* translators: %d: percentage of the steps done */
						__( '%d%% secured' ),
						percent
					) }
				</span>
			}
			hasData
			divided={ false }
		>
			<div className={ styles.body }>
				<div
					role="progressbar"
					aria-label={ __( 'Getting started progress' ) }
					aria-valuemin={ 0 }
					aria-valuemax={ total }
					aria-valuenow={ done }
					aria-valuetext={ sprintf(
						/* translators: 1: steps done, 2: steps in total */
						__( '%1$d of %2$d done' ),
						done,
						total
					) }
					className={ styles.track }
				>
					<div
						className={ styles.fill }
						style={ { width: `${ percent }%` } }
					/>
				</div>
				<div className={ styles.rule } />
				{ /* Announces a step that changed here, such as the switch's. */ }
				<span role="status" className={ styles.status }>
					{ status }
				</span>
				<ul className={ styles.steps }>
					{ rows.map( ( step ) => (
						// A mouse convenience only: the keyboard reaches the same
						// through the row's own control, its chevron or switch.
						<li
							key={ step.key }
							className={ classNames(
								styles.step,
								leads( step ) && styles.stepLink,
								StepControls.TOGGLE === step.control &&
									styles.stepToggle,
								( leads( step ) || switchAction( step ) ) &&
									styles.stepSwitch
							) }
							{ ...rowProps( step ) }
						>
							<div className={ styles.item }>
								<StatusMark step={ step } />
								<div className={ styles.content }>
									<span
										id={ titleId( step ) }
										className={ styles.title }
									>
										{ step.title }
									</span>
									<span className={ styles.description }>
										{ step.description }
									</span>
								</div>
							</div>
							{ CONTROL[ step.control ]( step ) }
						</li>
					) ) }
				</ul>
			</div>
		</PageCard>
	);
};
