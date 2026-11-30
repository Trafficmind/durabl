import { Fragment } from '@wordpress/element';
import { TruncatedLabel } from 'components/TruncatedLabel';
import styles from '../../scan.module.css';

/**
 * Card footer of N stats (Figma 9727:111889): a 32px accent icon tile over the
 * value and its label, separated by vertical dividers.
 * @param {Object} root0
 * @param {Array}  root0.stats [{ icon: Node, value: string, label: string }]
 */
export const ScanCardStats = ( { stats } ) => (
	<div className={ styles.cardStats }>
		{ stats.map( ( stat, i ) => (
			<Fragment key={ stat.label }>
				{ i > 0 && <span className={ styles.cardStatDivider } /> }
				<div className={ styles.cardStat }>
					<span className={ styles.cardStatIcon }>{ stat.icon }</span>
					<div className={ styles.cardStatText }>
						<TruncatedLabel
							bare
							className={ styles.cardStatValue }
							text={ stat.value }
						/>
						<span className={ styles.cardStatLabel }>
							{ stat.label }
						</span>
					</div>
				</div>
			</Fragment>
		) ) }
	</div>
);
