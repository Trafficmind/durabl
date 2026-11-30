import { __ } from 'lib/i18n';
import { CountryTrafficSection } from 'components/CountryTrafficSection';
import { hasNonZeroValue } from 'components/graphics/graphicUtils';
import { useBlockedByCountry } from './hooks/useBlockedByCountry';

// Full thousands-separated count for the map tooltip ("1,898").
const toFullCount = ( value ) => Number( value ).toLocaleString();

const BlockedByCountry = ( { analytics, unavailable, hasData } ) => {
	const { chartData, maxValue, countries } = useBlockedByCountry( {
		analytics,
	} );
	const hasCountryData = hasNonZeroValue( chartData, [ 'value' ] );

	return (
		<CountryTrafficSection
			map={ {
				title: __( 'Requests by country' ),
				subtitle: __( 'View request distribution by country' ),
				chartData,
				maxValue,
				formatValue: toFullCount,
				isEmpty: ! hasCountryData,
				unavailable,
				hasData,
			} }
			countries={ {
				title: __( 'Traffic by country' ),
				subtitle: __( 'Compare request volume by country' ),
				totalLabel: __( 'Total requests' ),
				rows: hasCountryData ? countries.rows : [],
				other: countries.other,
				totalText: countries.totalText,
				max: countries.max,
				unavailable,
				emptyTitle: __( 'No traffic yet' ),
				emptyDescription: __(
					'Traffic by country will appear once requests are analyzed'
				),
			} }
		/>
	);
};

export default BlockedByCountry;
