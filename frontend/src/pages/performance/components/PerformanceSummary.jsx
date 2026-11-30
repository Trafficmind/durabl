import ScoreCard from './ScoreCard';
import MetricsGrid from './MetricsGrid';
import { PageCard } from 'components/PageCard';

import styles from '../performance.module.css';

function PerformanceSummary( { score, audits } ) {
	const screenshotSrc = audits?.[ 'final-screenshot' ]?.details?.data;

	return (
		<PageCard rounded contentClassName={ styles.summaryCard }>
			{ screenshotSrc && (
				<div className={ styles.screenshotBox }>
					<img
						src={ screenshotSrc }
						alt=""
						className={ styles.screenshot }
					/>
				</div>
			) }
			<ScoreCard score={ score } />
			<MetricsGrid audits={ audits } />
		</PageCard>
	);
}

export default PerformanceSummary;
