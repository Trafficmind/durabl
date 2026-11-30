import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { CheckLucideIcon } from 'assets/icons';

import { edgeStats, networkFeatures } from '../../constants';
import { NetworkMap } from './NetworkMap';

import styles from './styles.module.css';

// Figma's 1.3px stroke on a 20px glyph, in the icons' 24-unit box.
const ICON_STROKE = ( 1.3 * 24 ) / 20;

/**
 * The edge network (Figma 11418:310325): the pitch with its features beside
 * the map, then the network's figures.
 */
export const GlobalNetwork = () => (
	<PageCard contentClassName={ styles.network }>
		<div className={ styles.lead }>
			<div className={ styles.intro }>
				<div className={ styles.pitch }>
					<h2 className={ styles.title }>
						{ __(
							'Distributed protection across a global network'
						) }
					</h2>
					<p className={ styles.text }>
						{ __(
							'Trafficmind distributes incoming traffic across its Anycast network and applies mitigation at multiple edge locations to reduce load on your origin.'
						) }
					</p>
				</div>
				<ul className={ styles.features }>
					{ networkFeatures().map( ( { key, label } ) => (
						<li key={ key } className={ styles.feature }>
							<CheckLucideIcon
								size={ 20 }
								strokeWidth={ ICON_STROKE }
							/>
							{ label }
						</li>
					) ) }
				</ul>
			</div>
			<NetworkMap />
		</div>
		<ul className={ styles.stats }>
			{ edgeStats().map( ( { key, Icon, value, label } ) => (
				<li key={ key } className={ styles.stat }>
					<span className={ styles.disc }>
						<Icon size={ 20 } strokeWidth={ ICON_STROKE } />
					</span>
					<span className={ styles.statText }>
						<span className={ styles.statValue }>{ value }</span>
						<span className={ styles.statLabel }>{ label }</span>
					</span>
				</li>
			) ) }
		</ul>
	</PageCard>
);
