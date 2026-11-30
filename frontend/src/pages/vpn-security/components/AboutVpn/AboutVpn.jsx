import { __ } from 'lib/i18n';

import { aboutPoints, tunnelSteps } from '../../content';
import { VpnGlyph } from '../VpnGlyph';
import { TunnelDiagram } from './TunnelDiagram';

import styles from './styles.module.css';

/**
 * "How ApexGuard VPN works" — what the VPN does, beside the three stages a
 * connection goes through and the tunnel they draw.
 */
export const AboutVpn = () => (
	<section
		className={ styles.about }
		aria-label={ __( 'What is ApexGuard VPN' ) }
	>
		<div className={ styles.intro }>
			<div className={ styles.titles }>
				<h2 className={ styles.title }>
					{ __( 'How ApexGuard VPN works' ) }
				</h2>
				<p className={ styles.lead }>
					{ __(
						'ApexGuard VPN routes device traffic through an encrypted tunnel to a VPN server, helping protect data in transit on untrusted networks.'
					) }
				</p>
			</div>
			<ul className={ styles.points }>
				{ aboutPoints().map( ( point ) => (
					<li key={ point.key } className={ styles.point }>
						<span className={ styles.disc }>
							<VpnGlyph name={ point.icon } />
						</span>
						<span className={ styles.pointText }>
							<span className={ styles.pointTitle }>
								{ point.title }
							</span>
							<span className={ styles.pointLine }>
								{ point.text }
							</span>
						</span>
					</li>
				) ) }
			</ul>
		</div>
		<div className={ styles.panel }>
			<ol className={ styles.steps }>
				{ tunnelSteps().map( ( step, index ) => (
					<li key={ step.key } className={ styles.step }>
						<span className={ styles.number } aria-hidden="true">
							{ index + 1 }
						</span>
						<span className={ styles.stepText }>
							<span className={ styles.stepTitle }>
								{ step.title }
							</span>
							<span className={ styles.stepLine }>
								{ step.text }
							</span>
						</span>
					</li>
				) ) }
			</ol>
			<TunnelDiagram />
		</div>
	</section>
);
