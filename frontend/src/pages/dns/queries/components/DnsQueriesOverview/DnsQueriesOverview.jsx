import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { RankedBarList } from 'components/RankedBarList';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { useDnsQueriesOverview } from './hooks/useDnsQueriesOverview';

import styles from './styles.module.css';

/**
 * One top-N list inside the overview card: a bordered tile (not a card in the
 * card) with its title over the shared ranked bars.
 *
 * @param {Object}  props
 * @param {string}  props.title
 * @param {Array}   props.rows        `{ label, value, valueText }[]`
 * @param {boolean} props.unavailable the overview read failed
 */
const OverviewTile = ( { title, rows, unavailable } ) => (
	<section className={ styles.tile }>
		<h3 className={ styles.title }>{ title }</h3>
		<RankedBarList
			items={ rows }
			emptyState={
				<NoData
					label={ __( 'No DNS query data yet' ) }
					unavailable={ unavailable }
				/>
			}
		/>
	</section>
);

const DnsQueriesOverview = ( {
	data,
	items,
	handleItemsChange,
	unavailable,
} ) => {
	const { sections, itemsOptions, onItemsChange } = useDnsQueriesOverview( {
		data,
		items,
		handleItemsChange,
	} );

	return (
		<PageCard
			unavailable={ unavailable }
			title={ __( 'DNS query overview' ) }
			subtitle={ __( 'Review key DNS query statistics by category' ) }
			// The items count is part of this card's query, so it can change the
			// card's verdict — it stays when the read fails (see persistentActions).
			persistentActions={
				<HeaderSelect
					options={ itemsOptions }
					value={ items }
					onChange={ onItemsChange }
				/>
			}
			titleContainerClassName={ styles.titleBlock }
			// The lists sit 16px under the heading, no line between (Figma).
			divided={ false }
			contentClassName={ styles.grid }
		>
			{ sections.map( ( section ) => (
				<OverviewTile
					key={ section.key }
					title={ section.title }
					rows={ section.rows }
					unavailable={ unavailable }
				/>
			) ) }
		</PageCard>
	);
};

export default DnsQueriesOverview;
