import { __ } from 'lib/i18n';
import flowConnectors from 'assets/illustrations/ddos-protection/flow-connectors.svg';
import traffic from 'assets/illustrations/ddos-protection/traffic.svg';
import edgeCloud from 'assets/illustrations/ddos-protection/edge-cloud.svg';
import site from 'assets/illustrations/ddos-protection/site.svg';

import { decisions } from '../../constants';

import styles from './styles.module.css';

// The edge's server chips, three by two.
const EDGE_SERVERS = [ 'a', 'b', 'c', 'd', 'e', 'f' ];

// Figma's 1.3px stroke on a 16px glyph, in the icons' 24-unit box.
const ICON_STROKE = ( 1.3 * 24 ) / 16;

/**
 * Incoming traffic → the Trafficmind edge → a decision per request → the
 * WordPress site, on the design's fixed 868 × 244 canvas (Figma
 * 11418:310129). One image to assistive technology, described in a
 * sentence; the parts inside are hidden from it.
 */
export const EdgeDiagram = () => (
	<div
		className={ styles.diagram }
		role="img"
		aria-label={ __(
			'Incoming traffic reaches the Trafficmind edge, which blocks, challenges, rate limits or allows each request before it continues toward your WordPress site.'
		) }
	>
		<div className={ styles.canvas } aria-hidden="true">
			<img
				className={ styles.connectors }
				src={ flowConnectors }
				alt=""
				width={ 868 }
				height={ 244 }
			/>
			<span className={ styles.traffic }>
				<img src={ traffic } alt="" width={ 96 } height={ 60 } />
				<span className={ styles.nodeLabel }>
					{ __( 'Incoming traffic' ) }
				</span>
			</span>
			<span className={ styles.edge }>
				<img src={ edgeCloud } alt="" width={ 140 } height={ 79 } />
				<span className={ styles.servers }>
					{ EDGE_SERVERS.map( ( key ) => (
						<span key={ key } className={ styles.server }>
							<span className={ styles.serverDot } />
							<span className={ styles.serverLine } />
						</span>
					) ) }
				</span>
				<span className={ styles.edgeLabel }>
					{ __( 'Trafficmind Edge' ) }
				</span>
			</span>
			<span className={ styles.decisionsLabel }>
				{ __( 'Traffic decisions' ) }
			</span>
			{ decisions().map( ( { key, Icon, label } ) => (
				<span
					key={ key }
					className={ styles.decision }
					data-decision={ key }
				>
					<span className={ styles.decisionTile }>
						<Icon size={ 16 } strokeWidth={ ICON_STROKE } />
					</span>
					<span className={ styles.decisionLabel }>{ label }</span>
				</span>
			) ) }
			<span className={ styles.site }>
				<img src={ site } alt="" width={ 160 } height={ 148 } />
				<span className={ styles.nodeLabel }>
					{ __( 'Your WordPress site' ) }
				</span>
			</span>
		</div>
	</div>
);
