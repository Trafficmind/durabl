import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';

import { steps } from '../../constants';

import styles from './styles.module.css';

/**
 * "How DDoS protection works" (Figma 11418:310247) — the four steps a request
 * goes through, under the card's own title and subtitle.
 */
export const HowItWorks = () => (
	<PageCard
		title={ __( 'How DDoS protection works' ) }
		subtitle={ __(
			'When your domain is routed through Trafficmind, traffic is inspected at the edge. Suspicious requests may be blocked, challenged or rate-limited before reaching your origin.'
		) }
		divided={ false }
		contentClassName={ styles.grid }
	>
		{ steps().map( ( step, index ) => (
			<div key={ step.key } className={ styles.step }>
				<span className={ styles.number } aria-hidden="true">
					{ index + 1 }
				</span>
				<span className={ styles.text }>
					<span className={ styles.title }>{ step.title }</span>
					<span className={ styles.line }>{ step.text }</span>
				</span>
			</div>
		) ) }
	</PageCard>
);
