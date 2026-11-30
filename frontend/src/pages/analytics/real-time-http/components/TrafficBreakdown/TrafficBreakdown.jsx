import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { PageCard } from 'components/PageCard';
import { PageContainer } from 'components/PageContainer';
import { BreakdownCard } from 'components/BreakdownCard';
import { Flag } from 'components/Flag';
import { getBrowserIconUrl } from 'lib/browserIcons';
import { TRAFFIC_METRICS } from '../../../constants';
import { useTrafficBreakdown } from './hooks/useTrafficBreakdown';

import styles from './styles.module.css';

// Map an item's icon descriptor to a rendered node: flag emoji, coloured
// status dot, or a browser logo.
const iconFor = ( item ) => {
	if ( item.flagCode ) {
		return <Flag code={ item.flagCode } size={ 22 } />;
	}
	if ( item.dotColor ) {
		return (
			<span
				className={ styles.dot }
				style={ { background: item.dotColor } }
			/>
		);
	}
	if ( item.browser ) {
		return (
			<img
				className={ styles.browserIcon }
				src={ getBrowserIconUrl( item.iconKey ) }
				alt=""
				width={ 22 }
				height={ 22 }
			/>
		);
	}
	return undefined;
};

export const TrafficBreakdown = ( {
	period,
	metric = TRAFFIC_METRICS.REQUESTS,
	isInitialized = false,
} ) => {
	const {
		unavailable,
		hasData,
		category,
		setCategory,
		categoryOptions,
		itemsCount,
		setItemsCount,
		itemsOptions,
		title,
		cards,
	} = useTrafficBreakdown( { period, metric, isInitialized } );

	return (
		<PageCard
			unavailable={ unavailable }
			hasData={ hasData }
			// No line under the header: the cards below carry their own outline
			// (Figma 2421:4697).
			divided={ false }
			title={ title }
			subtitle={ __( 'Group requests by country, data center or host' ) }
			actions={
				<div className={ styles.selects }>
					<HeaderSelect
						options={ categoryOptions }
						value={ category }
						onChange={ setCategory }
					/>
					<HeaderSelect
						options={ itemsOptions }
						value={ itemsCount }
						onChange={ setItemsCount }
					/>
				</div>
			}
		>
			<PageContainer wrap="wrap" className={ styles.content }>
				{ cards.map( ( card ) => (
					<BreakdownCard
						unavailable={ unavailable }
						key={ card.key }
						nested
						title={ card.title }
						items={ card.items.map( ( item ) => ( {
							...item,
							icon: iconFor( item ),
						} ) ) }
					/>
				) ) }
			</PageContainer>
		</PageCard>
	);
};
