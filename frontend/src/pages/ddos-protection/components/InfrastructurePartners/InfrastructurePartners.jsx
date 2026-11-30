import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';

import { PARTNERS } from '../../constants';

import styles from './styles.module.css';

/**
 * The infrastructure partners the edge network runs on (Figma 11418:310686):
 * a tile per partner, its logo centred, under the card's own title.
 */
export const InfrastructurePartners = () => (
	<PageCard
		title={ __( 'Infrastructure partners' ) }
		divided={ false }
		contentClassName={ styles.partnerList }
	>
		{ PARTNERS.map( ( { key, name, logo, width, height } ) => (
			<div key={ key } className={ styles.partner } title={ name }>
				<img
					src={ logo }
					alt={ name }
					width={ width }
					height={ height }
				/>
			</div>
		) ) }
	</PageCard>
);
