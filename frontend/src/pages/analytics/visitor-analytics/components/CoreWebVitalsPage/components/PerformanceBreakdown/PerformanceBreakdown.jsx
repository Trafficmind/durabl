import { __ } from 'lib/i18n';

import { HeaderSelect } from 'components/HeaderSelect';
import { VitalsBreakdownCard } from './components/VitalsBreakdownCard';
import { usePerformanceBreakdown } from './hooks/usePerformanceBreakdown';
import { PageCard } from 'components/PageCard';

import styles from './styles.module.css';

/**
 * Performance Breakdown (Figma 135:9765) — two side-by-side cards showing INP
 * and CLS session counts broken down by browser, operating system, country and
 * (CLS only) URL, with a shared items selector.
 * @param {Object}  props
 * @param {string}  props.period
 * @param {boolean} props.isInitialized
 */
export const PerformanceBreakdown = ( { period, isInitialized } ) => {
	const { items, setItems, itemsOptions, inp, cls } = usePerformanceBreakdown(
		{ period, isInitialized }
	);

	return (
		<PageCard
			// No line under the header: the cards below carry their own outline
			// (Figma 3383:17054).
			divided={ false }
			title={ __( 'Performance breakdown' ) }
			subtitle={ __(
				'Benchmark INP and CLS by browser, operating system, country and URL'
			) }
			contentClassName={ styles.cards }
			// The items count is part of this card's query, so it can change the
			// card's verdict — it stays when the read fails (see persistentActions).
			persistentActions={
				<HeaderSelect
					options={ itemsOptions }
					value={ items }
					onChange={ setItems }
				/>
			}
		>
			<VitalsBreakdownCard
				percentages={ inp.percentages }
				tabs={ inp.tabs }
				activeKey={ inp.activeKey }
				onTabChange={ inp.setKey }
				rows={ inp.rows }
				axisMax={ inp.axisMax }
				axisTicks={ inp.axisTicks }
				unavailable={ inp.unavailable }
			/>

			<VitalsBreakdownCard
				percentages={ cls.percentages }
				tabs={ cls.tabs }
				activeKey={ cls.activeKey }
				onTabChange={ cls.setKey }
				rows={ cls.rows }
				axisMax={ cls.axisMax }
				axisTicks={ cls.axisTicks }
				unavailable={ cls.unavailable }
			/>
		</PageCard>
	);
};
