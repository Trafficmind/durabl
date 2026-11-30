import { __ } from 'lib/i18n';
import { Flag } from 'components/Flag';
import { DataTable } from 'components/DataTable';
import { OthersIcon } from 'components/OthersIcon';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useThreatSourcesByCountry } from './hooks/useThreatSourcesByCountry';
import styles from './styles.module.css';

// The country, the key column, takes twice a figure's share. The figures
// never give way: each is at least its head and its widest value, so a
// narrow card takes its room from the country's name alone.
const COUNTRY_TRACK = 'minmax( 0, 2fr )';
const METRIC_TRACK = 'minmax( max-content, 1fr )';

/**
 * Threat Sources by Country (Figma 8807:102194): the top countries with
 * requests / threats / visitors and their share, the rest summed under
 * "Others". The country's column is twice as wide as a figure's while they
 * fit; in a narrower card the figures keep their width and the country's
 * name is cut instead.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 * @param {string} root0.basis  basis for the card.
 */
export const ThreatSourcesByCountry = ( { period, basis } ) => {
	const { rows, unavailable, countryConsent } = useThreatSourcesByCountry( {
		period,
	} );

	const columns = [
		{
			key: 'country',
			header: __( 'Country' ),
			className: styles.colCountry,
			track: COUNTRY_TRACK,
			render: ( row ) => (
				<>
					{ row.other ? (
						<OthersIcon />
					) : (
						<Flag code={ row.code } size={ 22 } />
					) }
					<TruncatedLabel
						bare
						className={ styles.countryName }
						text={ row.name }
					/>
				</>
			),
		},
		{
			key: 'requests',
			header: __( 'Requests' ),
			className: styles.colMetric,
			track: METRIC_TRACK,
			render: ( row ) => row.requests,
		},
		{
			key: 'threats',
			header: __( 'Threats' ),
			className: styles.colMetric,
			track: METRIC_TRACK,
			render: ( row ) => row.threats,
		},
		{
			key: 'visitors',
			header: __( 'Visitors' ),
			className: styles.colMetric,
			track: METRIC_TRACK,
			render: ( row ) => row.visitors,
		},
		{
			key: 'share',
			header: __( 'Share' ),
			className: styles.colMetric,
			track: METRIC_TRACK,
			render: ( row ) => row.shareText,
		},
	];

	return (
		<DataTable
			variant="compact"
			unavailable={ unavailable }
			className={ styles.tableContent }
			title={ __( 'Threat origins by country' ) }
			subtitle={ __( 'View detected threats by source country' ) }
			columns={ columns }
			rows={ rows }
			getRowKey={ ( row ) => row.code }
			// A table has one line for its empty state, so the consent's title
			// alone; otherwise DataTable's own default.
			emptyLabel={ countryConsent?.title }
			basis={ basis }
		/>
	);
};
