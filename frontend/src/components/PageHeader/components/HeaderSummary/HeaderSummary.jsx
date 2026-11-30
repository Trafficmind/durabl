import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { QuickActionsMenu } from 'components/QuickActionsMenu';
import { Select } from 'components/Select';
import { useHeaderSummary } from './hooks/useHeaderSummary';
import styles from '../../styles.module.css';

const EMPTY_VALUE = '—';

/**
 * The WAF summary chips and the Quick actions menu above the page title — the
 * WAF mode, the Security Level and the Anomaly Threshold as selects, the rules
 * in force as a plain count — and the page's search box (Settings)
 * between them when it has one. A `status`
 * takes the chips' place (the Dashboard's status strip in its Setup checklist
 * state).
 *
 * @param {Object}   props
 * @param {Node}     [props.search]     the page's search box
 * @param {Node}     [props.status]     shown instead of the chips
 * @param {string[]} props.quickActions the page's Quick actions keys
 */
export const HeaderSummary = ( { search, status, quickActions } ) => {
	const {
		mode,
		paranoiaLevel,
		anomalyThreshold,
		rulesInForce,
		modeOptions,
		paranoiaOptions,
		thresholdOptions,
		settingsLocked,
		changeMode,
		changeParanoiaLevel,
		changeAnomalyThreshold,
	} = useHeaderSummary();

	const quickMenu = <QuickActionsMenu actions={ quickActions } />;

	return (
		<div
			className={ classNames(
				styles.headerTop,
				! search && styles.headerTopQuick
			) }
		>
			{ status || (
				<ul className={ styles.headerChips }>
					<li className={ styles.headerChipSelect }>
						<Select
							chipLabel={ __( 'WAF' ) }
							ariaLabel={ __( 'WAF' ) }
							options={ modeOptions }
							value={ mode }
							placeholder={ EMPTY_VALUE }
							onChange={ changeMode }
							disabled={ settingsLocked }
							menuWidth="max-content"
						/>
					</li>
					<li className={ styles.headerChipSelect }>
						<Select
							chipLabel={ __( 'Security Level' ) }
							ariaLabel={ __( 'Security Level' ) }
							options={ paranoiaOptions }
							value={ paranoiaLevel }
							placeholder={ EMPTY_VALUE }
							onChange={ changeParanoiaLevel }
							disabled={ settingsLocked }
							menuWidth="max-content"
						/>
					</li>
					<li className={ styles.headerChip }>
						{ __( 'OWASP Rules' ) }
						<strong>{ rulesInForce ?? EMPTY_VALUE }</strong>
					</li>
					<li className={ styles.headerChipSelect }>
						<Select
							chipLabel={ __( 'Anomaly Threshold' ) }
							ariaLabel={ __( 'Anomaly Threshold' ) }
							options={ thresholdOptions }
							value={ anomalyThreshold }
							placeholder={ EMPTY_VALUE }
							onChange={ changeAnomalyThreshold }
							disabled={ settingsLocked }
							menuWidth="max-content"
						/>
					</li>
				</ul>
			) }
			{ search ? (
				<div className={ styles.headerTopActions }>
					{ search }
					{ quickMenu }
				</div>
			) : (
				quickMenu
			) }
		</div>
	);
};
