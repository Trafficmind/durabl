import classNames from 'classnames';
import { CountryTrafficMapCard } from 'components/CountryTrafficMapCard';
import { TopCountries } from 'components/TopCountries';
import { PageContainer } from 'components/PageContainer';
import styles from './styles.module.css';

/**
 * The shared "country" analytics section: a world map card beside the Top
 * Countries card, side by side. Used by Real-time HTTP, Visitor Analytics,
 * AI Bot Detection and DNS — each supplies its own already-shaped `map` /
 * `countries` data (from its own data hook, rows via `buildTopCountries()`);
 * the layout + both cards live here once.
 *
 * @param {Object} props
 * @param {Object} props.map       props for CountryTrafficMapCard
 *                                 (`{ title, subtitle, chartData, maxValue,
 *                                 formatValue, isEmpty, unavailable, actions }`)
 * @param {Object} props.countries props for TopCountries
 *                                 (`{ title, subtitle, totalLabel, rows, other,
 *                                 totalText, max, unavailable, emptyTitle,
 *                                 emptyDescription }`)
 */
export const CountryTrafficSection = ( { map, countries } ) => (
	<PageContainer wrap="wrap" className={ styles.row }>
		<CountryTrafficMapCard { ...map } />
		<TopCountries
			{ ...countries }
			className={ classNames(
				styles.countriesCard,
				countries.className
			) }
		/>
	</PageContainer>
);
