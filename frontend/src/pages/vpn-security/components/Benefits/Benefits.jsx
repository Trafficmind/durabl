import { __ } from 'lib/i18n';

import { benefits } from '../../content';
import { SectionCard } from '../SectionCard';
import { InfoTile } from '../InfoTile';
import { VpnGlyph } from '../VpnGlyph';

import styles from './styles.module.css';

/**
 * "ApexGuard VPN benefits" — four reasons, one tile each.
 */
export const Benefits = () => (
	<SectionCard
		title={ __( 'ApexGuard VPN benefits' ) }
		subtitle={ __(
			'Additional connection privacy for eligible Durabl subscribers'
		) }
		bodyClassName={ styles.grid }
	>
		{ benefits().map( ( item ) => (
			<InfoTile
				key={ item.key }
				media={
					<span className={ styles.disc }>
						<VpnGlyph name={ item.icon } />
					</span>
				}
				title={ item.title }
				text={ item.text }
			/>
		) ) }
	</SectionCard>
);
