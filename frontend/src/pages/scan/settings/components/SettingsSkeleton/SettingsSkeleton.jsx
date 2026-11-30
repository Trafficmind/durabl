import { PageContainer } from 'components/PageContainer';
import { PageCard } from 'components/PageCard';
import styles from '../../settings.module.css';

// Layout-shaped placeholder shown while scan settings load, so the page keeps
// its two-column structure (header stays visible above) instead of collapsing
// to a single loading box. Built from the same `PageContainer` and `PageCard`s
// as the form in `ScanSettings`: the column gap and the cards' padding come
// from those components, so a skeleton drawn without them changed the gap and
// the inset of every block once the settings arrived.
export const SettingsSkeleton = () => (
	<PageContainer direction="row" className={ styles.settingsColumns }>
		<PageCard rounded contentClassName={ styles.scanTypeGaugeCard }>
			<div className={ `${ styles.sk } ${ styles.skGauge }` } />
			<div className={ `${ styles.sk } ${ styles.skPerformance }` } />
			<div className={ `${ styles.sk } ${ styles.skAdvanced }` } />
		</PageCard>
		<PageCard rounded contentClassName={ styles.mainChecksCard }>
			<div className={ `${ styles.sk } ${ styles.skMode }` } />
			<div className={ styles.typeGrid }>
				{ [ 0, 1, 2, 3 ].map( ( i ) => (
					<div
						key={ i }
						className={ `${ styles.sk } ${ styles.skType }` }
					/>
				) ) }
			</div>
			<div className={ `${ styles.sk } ${ styles.skChecks }` } />
		</PageCard>
	</PageContainer>
);
