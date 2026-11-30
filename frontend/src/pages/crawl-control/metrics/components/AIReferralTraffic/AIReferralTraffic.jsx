import { __ } from 'lib/i18n';

import { BreakdownCard } from 'components/BreakdownCard';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { NoData } from 'components/NoData';
import globeIcon from 'assets/icons/globe.svg';
import { useAIReferralTraffic } from './hooks/useAIReferralTraffic';
import { PageCard } from 'components/PageCard';

import s from './styles.module.css';

const SOURCE_TABS = [
	{ key: 'sources', label: __( 'Sources' ) },
	{ key: 'destinations', label: __( 'Destinations' ) },
];

const AIReferralTraffic = ( { filters, period } ) => {
	const {
		unavailable,
		isSourcesTrafficFilter,
		setFilterToSources,
		setFilterToDestinations,
		cards,
	} = useAIReferralTraffic( { filters, period } );

	return (
		<PageCard
			unavailable={ unavailable }
			title={ __( 'AI referral traffic' ) }
			subtitle={ __( 'View AI referral sources and landing pages' ) }
			headClassName={ s.head }
			titleContainerClassName={ s.titleBlock }
			actionsClassName={ s.actions }
			// No rule under the header (Figma).
			divided={ false }
			persistentActions={
				<HeaderSwitcher
					tabs={ SOURCE_TABS }
					activeKey={
						isSourcesTrafficFilter ? 'sources' : 'destinations'
					}
					onSelect={ ( key ) =>
						key === 'sources'
							? setFilterToSources()
							: setFilterToDestinations()
					}
					label={ __( 'Referral view' ) }
				/>
			}
			contentClassName={ s.cardsRow }
		>
			{ cards.length > 0 ? (
				cards.map( ( card ) => (
					<BreakdownCard
						key={ card.key }
						className={ s.card }
						title={ card.title }
						icon={
							card.iconUrl ? (
								<img
									src={ card.iconUrl }
									alt=""
									width={ 22 }
									height={ 22 }
									// Fall back to the generic globe icon
									// if the brand icon itself fails to
									// load, instead of leaving a blank gap.
									onError={ ( e ) => {
										e.currentTarget.onerror = null;
										e.currentTarget.src = globeIcon;
									} }
								/>
							) : undefined
						}
						items={ card.items }
					/>
				) )
			) : (
				<div className={ s.emptyState }>
					<NoData height={ 321 } unavailable={ unavailable } />
				</div>
			) }
		</PageCard>
	);
};

export default AIReferralTraffic;
