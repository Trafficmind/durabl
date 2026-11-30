import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { HeaderSwitcher } from 'components/HeaderSwitcher';
import { PageCard } from 'components/PageCard';
import { BreakdownCard } from 'components/BreakdownCard';
import { getBrowserIconUrl } from 'lib/browserIcons';
import { useVisitSourcesBreakdown } from './hooks/useVisitSourcesBreakdown';

import styles from './styles.module.css';

// Only the Source-browsers dimension carries an icon (a brand logo).
const iconFor = ( item ) =>
	item.browser ? (
		<img
			className={ styles.browserIcon }
			src={ getBrowserIconUrl( item.iconKey ) }
			alt=""
			width={ 22 }
			height={ 22 }
		/>
	) : undefined;

/**
 * Visit Sources Breakdown: visitor totals broken down by Sources (referers /
 * paths / hosts) or Clients (browsers / OS / device types). Visitor-Analytics
 * twin of the Real-time HTTP Traffic Breakdown.
 * @param {Object}  root0
 * @param {string}  root0.period
 * @param {string}  [root0.title]       section title (reflects the selected KPI)
 * @param {string}  [root0.subtitle]    section subtitle
 * @param {string}  [root0.metric]      'visits' | 'page_views' | 'page_load_time'
 * @param {boolean} root0.isInitialized
 */
export const VisitSourcesBreakdown = ( {
	period,
	title = __( 'Visit Sources Breakdown' ),
	subtitle = __( 'Analyze traffic across different dimensions' ),
	metric = 'visits',
	isInitialized = true,
} ) => {
	const {
		unavailable,
		hasData,
		category,
		setCategory,
		categoryTabs,
		itemsCount,
		setItemsCount,
		itemsOptions,
		cards,
	} = useVisitSourcesBreakdown( {
		period,
		metric,
		isInitialized,
	} );

	return (
		<PageCard
			unavailable={ unavailable }
			hasData={ hasData }
			// No line under the header: the cards below carry their own outline
			// (Figma 2421:4698).
			divided={ false }
			// The design puts the category first; the kept items count follows it.
			persistentActionsLast
			title={ title }
			subtitle={ subtitle }
			headClassName={ styles.head }
			actionsClassName={ styles.headerActions }
			// The items count is part of this card's query, so it can change the
			// verdict and stays when the read fails; the category only re-slices
			// data already fetched, so it goes with the data (see persistentActions).
			persistentActions={
				<HeaderSelect
					options={ itemsOptions }
					value={ itemsCount }
					onChange={ setItemsCount }
				/>
			}
			actions={
				<HeaderSwitcher
					tabs={ categoryTabs }
					activeKey={ category }
					onSelect={ setCategory }
					label={ __( 'Breakdown dimensions' ) }
				/>
			}
		>
			<div className={ styles.cards }>
				{ cards.map( ( card ) => (
					<BreakdownCard
						unavailable={ unavailable }
						key={ card.key }
						nested
						spread
						title={ card.title }
						items={ card.items.map( ( item ) => ( {
							...item,
							icon: iconFor( item ),
						} ) ) }
					/>
				) ) }
			</div>
		</PageCard>
	);
};
