import { __ } from 'lib/i18n';
import classNames from 'classnames';

import { CalendarFoldIcon, PrinterIcon } from 'assets/icons';
import { Select } from 'components/Select';
import { Button } from 'components/Button';
import { FiltersToggle } from 'components/FiltersToggle';
import { usePrintReport } from 'hooks/usePrintReport';
import { getPeriodOptions } from 'constants/periods';
import { PageCard } from 'components/PageCard';
import { canManageNetwork } from 'lib/networkScope';
import { QuickActionSets } from 'components/QuickActionsMenu';
import { HeaderSummary } from './components/HeaderSummary';
import { HeaderAccount } from './components/HeaderAccount';

import styles from './styles.module.css';

// The one list every page's selector renders. Deliberately not overridable per
// page: a narrowed copy is what let the CDN tab drift from the shared set, and
// every period-aware route now declares the same enum (see Api/CLAUDE.md).
const PERIOD_OPTIONS = getPeriodOptions();

/**
 * Shared page header (Figma 9749:120648) — the WAF summary and Quick actions
 * above, ruled off from title + subtitle on the left; on the right, the
 * caller's actions, the period selector and what follows it, Print and the
 * Trafficmind account, in that order. The account keeps the title row's top
 * right corner at every width: controls that no longer fit beside it wrap
 * under it, and up to 782px they move under the title while the account stays
 * beside it. The summary row and the account are the installation's, so they
 * show only on a screen that manages the network.
 * @param {Object}        props
 * @param {string}        props.title            page title
 * @param {string}        props.subtitle         page subtitle
 * @param {string}        props.period           selected period value
 * @param {Function}      props.onPeriodChange   period change handler
 * @param {string}        [props.printClass]     when set, shows a Print button that
 *                                               prints the region with this class
 * @param {boolean}       [props.printDisabled]  disables the Print button (e.g. a
 *                                               locked page whose content is a
 *                                               premium-preview sample, not a real
 *                                               report worth printing)
 * @param {Node|Function} [props.filtersContent] when set, shows a Filters button
 *                                               that toggles a panel with this content
 *                                               (replaces Print). A function receives a
 *                                               `close` callback: `(close) => Node`.
 * @param {boolean}       [props.showPeriod]     whether to render the period selector
 *                                               (default true); pass false on tabs
 *                                               with no time dimension (e.g. Settings)
 * @param {boolean}       [props.periodDisabled] disables the period selector, for a
 *                                               gated page whose content is a
 *                                               premium-preview sample — changing the
 *                                               range there refetches nothing and only
 *                                               suggests the sample is live data
 *                                               (pairs with `printDisabled`)
 * @param {string}        [props.upgradeReason]  gate `reason` (`needsSubscription`
 *                                               | `needsFeature` | `null`); shows the
 *                                               gradient premium CTA next to the
 *                                               title/subtitle unless `null` (pass the
 *                                               page's gate `reason`)
 * @param {Node}          [props.actions]        optional custom action nodes rendered
 *                                               first in the right-side group, before
 *                                               the period selector and Print
 * @param {Node}          [props.afterPeriod]    action nodes right after the period
 *                                               selector, before Print (Crawl
 *                                               Control's Quick settings)
 * @param {Node}          [props.note]           a line of context before the
 *                                               buttons, above them on narrow
 *                                               screens
 * @param {Node}          [props.search]         a search box between the WAF
 *                                               summary and Quick actions
 *                                               (Settings)
 * @param {string[]}      [props.quickActions]   the Quick actions menu's keys, in
 *                                               menu order; every page's three by
 *                                               default
 * @param {Node}          [props.status]         shown in place of the WAF summary
 *                                               chips; no page passes one today
 * @param {Function}      [props.onConnect]      the account block calls this
 *                                               instead of linking to Settings
 *                                               (Settings itself: connect while
 *                                               disconnected, disconnect while
 *                                               connected)
 * @param {boolean}       [props.showAccount]    whether to render the account
 *                                               block (default true); the Plans
 *                                               design's plan list puts its
 *                                               billing switch there instead
 *                                               (Figma 12056:345758)
 * @param {Node}          [props.children]       optional content below the header row
 *                                               (e.g. tabs), 20px beneath it
 * @param                 props.headClassName
 * @param                 props.className
 */
export const PageHeader = ( {
	title,
	subtitle,
	period,
	onPeriodChange,
	printClass,
	printDisabled = false,
	filtersContent,
	showPeriod = true,
	periodDisabled = false,
	upgradeReason = null,
	actions,
	afterPeriod,
	note,
	search,
	quickActions = QuickActionSets.DEFAULT,
	status,
	onConnect,
	showAccount = true,
	children,
	headClassName,
	actionsClassName,
	className,
} ) => {
	const print = usePrintReport( printClass );
	const network = canManageNetwork();
	const account = network && showAccount;

	const hasControls = Boolean(
		printClass || filtersContent || showPeriod || actions || afterPeriod
	);

	const hasActions = hasControls || upgradeReason || note || account;

	// The account follows the controls rather than closing their row, so it can
	// keep the title row's top right corner when they wrap under it or move
	// under the title (styles.module.css).
	const actionsContent = () =>
		hasActions && (
			<>
				{ note && <div className={ styles.note }>{ note }</div> }
				{ hasControls && (
					<div className={ styles.actions }>
						{ actions }

						{ filtersContent && (
							<FiltersToggle size="lg">
								{ filtersContent }
							</FiltersToggle>
						) }

						{ showPeriod && (
							<Select
								className={ styles.periodSelect }
								size="lg"
								align="right"
								// The pill hugs the selected label, so the menu sizes to
								// its longest option rather than to the trigger.
								menuWidth="max-content"
								trailingIcon={ <CalendarFoldIcon /> }
								options={ PERIOD_OPTIONS }
								value={ period }
								onChange={ onPeriodChange }
								disabled={ periodDisabled }
								placeholder={ __( 'Last 24 hours' ) }
							/>
						) }

						{ afterPeriod }

						{ printClass && (
							// The button set's m neutral outline with the printer
							// glyph (Figma 10696:257643).
							<Button
								variant="secondary"
								size="lg"
								className={ styles.printButton }
								icon={ <PrinterIcon /> }
								onClick={ print }
								disabled={ printDisabled }
							>
								{ __( 'Print' ) }
							</Button>
						) }
					</div>
				) }

				{ account && (
					<HeaderAccount
						onConnect={ onConnect }
						divided={ hasControls }
					/>
				) }
			</>
		);

	return (
		<PageCard
			title={ title }
			// No line between the title and the tab bar beneath it.
			divided={ false }
			className={ className }
			topContent={
				network && (
					<div className={ styles.topContent }>
						<HeaderSummary
							search={ search }
							status={ status }
							quickActions={ quickActions }
						/>
					</div>
				)
			}
			titleClassName={ styles.title }
			titleContainerClassName={ styles.titleContainer }
			subtitle={ subtitle }
			subtitleClassName={ styles.subtitle }
			headClassName={ classNames( styles.head, headClassName ) }
			actionsClassName={ classNames(
				styles.actionsContainer,
				actionsClassName
			) }
			actions={ actionsContent() }
			contentClassName={ styles.content }
		>
			{ children }
		</PageCard>
	);
};
