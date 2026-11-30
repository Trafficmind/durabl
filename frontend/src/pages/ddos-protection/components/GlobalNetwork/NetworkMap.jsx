import { __ } from 'lib/i18n';
import networkMap from 'assets/illustrations/ddos-protection/network-map.svg';
import edgeCloud from 'assets/illustrations/ddos-protection/edge-cloud.svg';

import { regions } from '../../constants';

import styles from './styles.module.css';

/**
 * The edge's locations on a dotted world map (Figma 11418:310329): routes
 * from the edge to five regions, each pinned with its name, on the design's
 * fixed 689 × 292 panel. One image to assistive technology, described in a
 * sentence.
 */
export const NetworkMap = () => (
	<div
		className={ styles.map }
		role="img"
		aria-label={ __(
			'World map of Trafficmind edge locations in North America, South America, Europe, Asia and Australia'
		) }
	>
		<div className={ styles.mapCanvas } aria-hidden="true">
			<img
				className={ styles.mapLayer }
				src={ networkMap }
				alt=""
				width={ 689 }
				height={ 292 }
			/>
			<img
				className={ styles.edgeCloud }
				src={ edgeCloud }
				alt=""
				width={ 140 }
				height={ 79 }
			/>
			<span className={ styles.edgeLabel }>
				{ __( 'Trafficmind Edge' ) }
			</span>
			{ regions().map( ( { key, label, left, top } ) => (
				<span
					key={ key }
					className={ styles.region }
					style={ { left, top } }
				>
					{ label }
					<span className={ styles.regionDot } />
				</span>
			) ) }
		</div>
	</div>
);
