import { __ } from 'lib/i18n';

import { CountryTrafficSection } from 'components/CountryTrafficSection';
import { CHART_ACCENT, CHART_HIGHLIGHT } from 'lib/colors';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useDnsGlobalTrafficMap } from './hooks/useDnsGlobalTrafficMap';

const toFullCount = ( value ) => Number( value ).toLocaleString( 'en-US' );

const DnsGlobalTrafficMap = ( { datacenterCounts, unavailable } ) => {
	const { chartData, maxValue, countries } =
		useDnsGlobalTrafficMap( datacenterCounts );
	const hasTrafficData = hasNonZeroValue( chartData, [ 'value' ] );

	return (
		<CountryTrafficSection
			map={ {
				title: __( 'Global traffic map' ),
				subtitle: __( 'View DNS query distribution by country' ),
				chartData,
				maxValue,
				formatValue: toFullCount,
				color: CHART_ACCENT,
				hoverColor: CHART_HIGHLIGHT,
				unavailable,
			} }
			countries={ {
				title: __( 'Traffic by country' ),
				subtitle: __( 'Compare request volume by country' ),
				totalLabel: __( 'Total queries' ),
				rows: hasTrafficData ? countries.rows : [],
				other: countries.other,
				totalText: countries.totalText,
				max: countries.max,
				unavailable,
				emptyTitle: __( 'No DNS traffic yet' ),
				emptyDescription: __(
					'DNS traffic by country will appear once queries are received'
				),
			} }
		/>
	);
};

export default DnsGlobalTrafficMap;
