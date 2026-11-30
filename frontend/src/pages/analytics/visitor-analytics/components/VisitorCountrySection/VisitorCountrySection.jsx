import { __ } from 'lib/i18n';
import { CountryTrafficSection } from 'components/CountryTrafficSection';
import { useVisitorTrafficMap } from './hooks/useVisitorTrafficMap';
import { useVisitorCountryRanking } from './hooks/useVisitorCountryRanking';

const toFullCount = ( v ) => Number( v ).toLocaleString();

/**
 * Visitor Analytics country section: Traffic Map + Country Ranking, built on
 * the shared CountryTrafficSection. Titles/subtitles reflect the selected KPI
 * (passed down from the page); page-load values render in milliseconds.
 * @param root0
 * @param root0.period
 * @param root0.metric
 * @param root0.isInitialized
 * @param root0.mapTitle
 * @param root0.mapSubtitle
 * @param root0.rankTitle
 * @param root0.rankSubtitle
 * @param root0.rankEmptyTitle
 * @param root0.rankEmptyDescription
 */
export const VisitorCountrySection = ( {
	period,
	metric = 'visits',
	isInitialized = true,
	mapTitle = __( 'Traffic Map' ),
	mapSubtitle = __( 'Worldwide traffic distribution' ),
	rankTitle = __( 'Country Ranking' ),
	rankSubtitle = __( 'Top traffic sources by country' ),
	rankEmptyTitle = __( 'No visitor data yet' ),
	rankEmptyDescription = __(
		'Visitor activity will appear here once your site receives traffic'
	),
} ) => {
	const map = useVisitorTrafficMap( { period, metric, isInitialized } );
	const rank = useVisitorCountryRanking( { period, metric, isInitialized } );

	return (
		<CountryTrafficSection
			map={ {
				title: mapTitle,
				subtitle: mapSubtitle,
				chartData: map.chartData,
				maxValue: map.maxValue,
				formatValue: toFullCount,
				isEmpty: map.isEmpty,
				unavailable: map.unavailable,
				emptyTitle: rank.countryConsent?.title,
				emptyDescription: rank.countryConsent?.description,
			} }
			countries={ {
				title: rankTitle,
				subtitle: rankSubtitle,
				totalLabel: rank.totalLabel,
				rows: map.hasData ? rank.rows : [],
				other: rank.other,
				totalText: rank.totalText,
				max: rank.max,
				unavailable: rank.unavailable,
				emptyTitle: rank.countryConsent?.title ?? rankEmptyTitle,
				emptyDescription:
					rank.countryConsent?.description ?? rankEmptyDescription,
			} }
		/>
	);
};
