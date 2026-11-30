import { __ } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import { Select } from 'components/Select';
import { TruncatedLabel } from 'components/TruncatedLabel';
import DrawerHead from './DrawerHead';
import { useCompareRuns } from '../hooks/useCompareRuns';
import styles from '../performance.module.css';

const OLDER_LABEL_ID = 'durabl-compare-older';
const NEWER_LABEL_ID = 'durabl-compare-newer';

/**
 * Compare runs (Figma 12712:149497), the drawer's second view: two successful
 * runs of the URL, picked in the Older run and Newer run selects side by
 * side, and their stored metrics with the change between them. The arrow
 * returns to the run history.
 *
 * @param {Object}   props
 * @param {string}   props.url        the compared URL
 * @param {Function} props.headingRef the heading's ref (`DrawerHead`)
 * @param {Function} props.onBack     returns to the run history
 * @param {Function} props.onClose    closes the drawer
 */
export default function CompareRuns( { url, headingRef, onBack, onClose } ) {
	const {
		columns,
		isLoading,
		unavailable,
		olderOptions,
		newerOptions,
		olderId,
		newerId,
		setOlder,
		setNewer,
		metrics,
	} = useCompareRuns( url );

	return (
		<>
			<DrawerHead
				title={ __( 'Compare runs' ) }
				subtitle={
					<TruncatedLabel
						bare
						className={ styles.drawerUrl }
						text={ url }
					/>
				}
				headingRef={ headingRef }
				onBack={ onBack }
				onClose={ onClose }
			/>

			<div className={ styles.compareFields }>
				<div className={ styles.compareField }>
					<span
						id={ OLDER_LABEL_ID }
						className={ styles.compareLabel }
					>
						{ __( 'Older run' ) }
					</span>
					<Select
						size="lg"
						options={ olderOptions }
						value={ olderId }
						onChange={ setOlder }
						disabled={ olderOptions.length === 0 }
						ariaLabelledBy={ OLDER_LABEL_ID }
					/>
				</div>
				<div className={ styles.compareField }>
					<span
						id={ NEWER_LABEL_ID }
						className={ styles.compareLabel }
					>
						{ __( 'Newer run' ) }
					</span>
					<Select
						size="lg"
						options={ newerOptions }
						value={ newerId }
						onChange={ setNewer }
						disabled={ newerOptions.length === 0 }
						ariaLabelledBy={ NEWER_LABEL_ID }
					/>
				</div>
			</div>

			{ /* A plain block: `PageCard` grows in a flex column, which would
			     stretch the table's card to the panel's foot. */ }
			<div>
				<DataTable
					ariaLabel={ __( 'Compare runs' ) }
					frameless
					boxed
					rounded
					variant="relaxed"
					// The head's rule runs to the box's sides.
					rulesToEdges
					scrollMinWidth="min-content"
					columns={ columns }
					rows={ metrics }
					getRowKey={ ( metric ) => metric.key }
					isLoading={ isLoading }
					unavailable={ unavailable }
					emptyLabel={ __(
						'Two successful runs are needed to compare.'
					) }
					emptyHeight={ 200 }
				/>
			</div>
		</>
	);
}
