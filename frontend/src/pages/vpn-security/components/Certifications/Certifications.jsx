import { __ } from 'lib/i18n';
import { NoLogsIcon } from 'assets/icons';

import { certifications } from '../../content';
import { SectionCard } from '../SectionCard';
import { InfoTile } from '../InfoTile';

import styles from './styles.module.css';

/**
 * "Security and trust" — the partner's certifications, and its no-logs policy
 * across the last two columns.
 */
export const Certifications = () => (
	<SectionCard
		title={ __( 'Security and trust' ) }
		subtitle={ __(
			'Review applicable security certifications and privacy commitments'
		) }
		bodyClassName={ styles.grid }
	>
		{ certifications().map( ( item ) => (
			<InfoTile
				key={ item.key }
				media={
					<img
						className={ styles.badge }
						src={ item.badge }
						alt=""
						width="56"
						height="56"
					/>
				}
				title={ item.title }
				text={ item.text }
			/>
		) ) }
		<InfoTile
			highlight
			media={
				<span className={ styles.disc }>
					<NoLogsIcon size={ 32 } strokeWidth={ 0.975 } />
				</span>
			}
			title={ __( 'No-logs policy' ) }
			text={ __(
				'ApexGuard states that it does not log browsing history or traffic contents'
			) }
		/>
	</SectionCard>
);
