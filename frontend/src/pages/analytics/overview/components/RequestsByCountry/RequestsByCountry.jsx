import { __ } from 'lib/i18n';
import { TopCountries } from 'components/TopCountries';
import { useRequestsByCountry } from './hooks/useRequestsByCountry';
import styles from './styles.module.css';

export const RequestsByCountry = ( { period, isInitialized = false } ) => {
	const { rows, other, totalText, max, unavailable, countryConsent } =
		useRequestsByCountry( { period, isInitialized } );

	return (
		<TopCountries
			className={ styles.card }
			title={ __( 'Top countries' ) }
			subtitle={ __( 'View the countries sending the most requests' ) }
			totalLabel={ __( 'Total requests' ) }
			rows={ rows }
			other={ other }
			totalText={ totalText }
			max={ max }
			unavailable={ unavailable }
			emptyTitle={ countryConsent?.title ?? __( 'No traffic data yet' ) }
			emptyDescription={
				countryConsent?.description ??
				__(
					'Traffic statistics will appear when your site receives requests'
				)
			}
		/>
	);
};
