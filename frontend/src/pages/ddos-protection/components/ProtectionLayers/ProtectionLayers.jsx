import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';

import { layers } from '../../constants';

import styles from './styles.module.css';

// Figma's 1.3px stroke on a 20px glyph, in the icons' 24-unit box.
const ICON_STROKE = ( 1.3 * 24 ) / 20;

/**
 * "Protection across network layers" (Figma 11418:310289) — what the edge
 * stops at the network, transport and application layers, under the card's own
 * title and subtitle.
 */
export const ProtectionLayers = () => (
	<PageCard
		title={ __( 'Protection across network layers' ) }
		subtitle={ __(
			'Trafficmind applies mitigation controls at different network and application layers'
		) }
		divided={ false }
		contentClassName={ styles.grid }
	>
		{ layers().map( ( { key, Icon, title, text } ) => (
			<div key={ key } className={ styles.layer }>
				<span className={ styles.disc }>
					<Icon size={ 20 } strokeWidth={ ICON_STROKE } />
				</span>
				<span className={ styles.text }>
					<span className={ styles.title }>{ title }</span>
					<span className={ styles.line }>{ text }</span>
				</span>
			</div>
		) ) }
	</PageCard>
);
