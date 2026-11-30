import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { isMultisite } from 'lib/networkScope';
import { DataTable } from 'components/DataTable';
import { PremiumBadge } from 'components/PremiumBadge';
import { PremiumLockSection } from 'components/PremiumLockSection';
import { useTrackedUrls } from '../hooks/useTrackedUrls';
import PerformancePathPicker from './PerformancePathPicker';
import styles from '../performance.module.css';
/**
 * The tracked URLs: the Performance page's one paid section. Without the
 * capability it shows sample rows under a `PremiumLockSection` (the upsell on
 * hover) and a `PremiumBadge`, while the rest of the page stays free.
 */
export default function TrackedUrlsCard() {
	const tracked = useTrackedUrls();
	return (
		<PremiumLockSection
			locked={ tracked.locked }
			reason={ tracked.reason }
			capability={ tracked.capability }
			title={ __( 'Tracked URLs' ) }
			description={ __( 'Test your key pages automatically every day' ) }
		>
			<TrackedUrlsTable tracked={ tracked } />
		</PremiumLockSection>
	);
}

/**
 * The tracked URLs' table, with its add form and budget counter.
 *
 * @param {Object} props
 * @param {Object} props.tracked `useTrackedUrls()`'s answer.
 */
function TrackedUrlsTable( { tracked } ) {
	return (
		<DataTable
			title={ __( 'Tracked URLs' ) }
			subtitle={ __(
				'Scheduled tests run no more than once every 24 hours and may be delayed when capacity is limited.'
			) }
			headerActions={ tracked.locked && <PremiumBadge /> }
			divided={ false }
			toolbar={
				<div className={ `${ styles.toolbar } ${ styles.toolbarRow }` }>
					{ tracked.canManage && (
						<form
							className={ styles.toolbarRow }
							onSubmit={ tracked.add }
						>
							<PerformancePathPicker
								{ ...tracked }
								label={ __( 'Path to track' ) }
								disabled={ tracked.busy || tracked.full }
							/>
							<Button
								type="submit"
								disabled={
									tracked.busy ||
									tracked.full ||
									tracked.error
								}
							>
								{ __( 'Add URL' ) }
							</Button>
						</form>
					) }
					{ /* The limit counter at the row's end (Figma 12600:174449). */ }
					<span role="status" className={ styles.limit }>
						{ tracked.data
							? createInterpolateElement(
									sprintf(
										/* translators: 1: tracked URL count, 2: tracked URL limit. Keep the <used> tags around the first number. */
										_n(
											'<used>%1$s</used> of %2$s URL on this site',
											'<used>%1$s</used> of %2$s URLs on this site',
											tracked.data.limit
										),
										tracked.data.used,
										tracked.data.limit
									),
									{
										used: (
											<span
												className={ styles.limitUsed }
											/>
										),
									}
							  )
							: '—' }
					</span>
				</div>
			}
			ariaLabel={ __( 'Tracked URLs' ) }
			boxed
			variant="relaxed"
			rowsDivided
			// The head's and the rows' rules run to the box's sides.
			rulesToEdges
			columns={ tracked.columns }
			rows={ tracked.rows }
			getRowKey={ ( item ) => item.id }
			isLoading={ tracked.loading }
			unavailable={ tracked.error }
			keepControls={ tracked.keepControls }
			emptyLabel={ __( 'No URLs are tracked yet' ) }
			emptyHeight={ 96 }
			pagination={ tracked.pagination }
			footer={
				tracked.canManage &&
				isMultisite() && (
					<p className={ styles.trackedNote }>
						{ __(
							'Pages of the main site are tracked from here. Other sites of the network cannot be added.'
						) }
					</p>
				)
			}
		/>
	);
}
