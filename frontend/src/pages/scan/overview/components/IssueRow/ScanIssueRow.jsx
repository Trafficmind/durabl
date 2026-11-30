import { __ } from 'lib/i18n';
import { ChevronRightIcon } from 'assets/icons';
import { ScanSeverityBadge } from '../../../common/ScanSeverityBadge';
import { IssueDetails } from './IssueDetails';
import { useIssueRow } from './hooks/useIssueRow';
import { IgnoreButton } from '../IgnoreButton';
import { Badge } from 'components/Badge';
import { UpgradePremiumButton } from 'components/UpgradePremiumButton';
import { FeatureKeys } from 'lib/featureKeys';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { BlockAccessDialog } from '../BlockAccessDialog';
import { RenameUserDialog } from '../RenameUserDialog';
import styles from '../../../scan.module.css';

/**
 * One finding row (Figma 10595:70679) — 46px: chevron, severity pill, finding
 * (title + meta subtitle, both ellipsised), and the actions kebab. A click
 * anywhere on the row but the actions expands it to the detail panel (Affected
 * CVEs, etc.); the chevron carries it for the keyboard, the one Tab stop that
 * does (the finding is text, not a second button doing the same).
 * @param root0
 * @param root0.issue
 * @param root0.onIgnore
 * @param root0.onUnignore
 * @param root0.onAction
 * @param root0.nested     drawn inside a plugin / theme group (Figma 10951:93382)
 * @param root0.trailing   a control drawn before the actions kebab
 * @param root0.menuItems  items listed above the kebab's ignore ones
 */
export const ScanIssueRow = ( {
	issue,
	onIgnore,
	onUnignore,
	onAction,
	nested = false,
	trailing = null,
	menuItems,
} ) => {
	const {
		expanded,
		meta,
		showUpgrade,
		aiGenerated,
		toggle,
		dialog,
		handleAction,
		closeDialog,
	} = useIssueRow( issue, onAction );

	return (
		<div>
			<div
				className={ `${ styles.srRowMain } ${
					nested ? styles.srRowNested : ''
				}` }
				onClick={ toggle }
				role="presentation"
			>
				<button
					type="button"
					className={ `${ styles.srChevron } ${
						expanded ? styles.srChevronOpen : ''
					}` }
					aria-expanded={ expanded }
					aria-label={ __( 'Toggle details' ) }
				>
					<ChevronRightIcon size={ 20 } strokeWidth={ 1.56 } />
				</button>

				<div className={ styles.srRowBody }>
					<div className={ styles.srSeverityCol }>
						<ScanSeverityBadge severity={ issue.severity } />
					</div>

					<div className={ styles.srFinding }>
						<TruncatedLabel
							bare
							className={ styles.srFindingTitle }
							text={
								<>
									{ aiGenerated && (
										<Badge className={ styles.srAiBadge }>
											{ __( 'AI' ) }
										</Badge>
									) }
									{ issue.short_message }
								</>
							}
						/>
						{ meta && (
							<TruncatedLabel
								bare
								className={ styles.srFindingSub }
								text={ meta }
							/>
						) }
					</div>

					{ showUpgrade && (
						<div
							className={ styles.srUpgradeCol }
							onClick={ ( e ) => e.stopPropagation() }
							role="presentation"
						>
							<UpgradePremiumButton
								reason="needsSubscription"
								capability={ FeatureKeys.FILE_INSPECTION }
							/>
						</div>
					) }
				</div>

				{ trailing && (
					<div
						className={ styles.srTrailingCol }
						onClick={ ( e ) => e.stopPropagation() }
						role="presentation"
					>
						{ trailing }
					</div>
				) }

				<div
					className={ styles.srActionsCol }
					onClick={ ( e ) => e.stopPropagation() }
					role="presentation"
				>
					<IgnoreButton
						issue={ issue }
						onIgnore={ onIgnore }
						onUnignore={ onUnignore }
						extraItems={ menuItems }
					/>
				</div>
			</div>

			{ expanded && (
				<div
					className={ `${ styles.srExpanded } ${
						nested ? styles.srExpandedNested : ''
					}` }
					onClick={ ( e ) => e.stopPropagation() }
					onKeyDown={ ( e ) => e.stopPropagation() }
					role="presentation"
				>
					<IssueDetails issue={ issue } onAction={ handleAction } />
				</div>
			) }
			{ 'block_access' === dialog && (
				<BlockAccessDialog issue={ issue } onClose={ closeDialog } />
			) }
			{ 'rename_user' === dialog && (
				<RenameUserDialog issue={ issue } onClose={ closeDialog } />
			) }
		</div>
	);
};
