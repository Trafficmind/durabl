import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { CircleCheckIcon, CircleAlertIcon } from 'assets/icons';
import { getScoreVariant } from '../constants';
import { PageCard } from 'components/PageCard';

import styles from '../performance.module.css';

const RATING = {
	good: {
		label: __( 'Excellent' ),
		Icon: CircleCheckIcon,
		valueClass: styles.scoreValueGood,
		badgeClass: styles.scoreBadgeGood,
	},
	average: {
		label: __( 'Needs improvement' ),
		Icon: CircleAlertIcon,
		valueClass: styles.scoreValueAverage,
		badgeClass: styles.scoreBadgeAverage,
	},
	poor: {
		label: __( 'Poor' ),
		Icon: CircleAlertIcon,
		valueClass: styles.scoreValuePoor,
		badgeClass: styles.scoreBadgePoor,
	},
};

function ScoreCard( { score } ) {
	const rating = RATING[ getScoreVariant( score ) ];
	const { Icon } = rating;

	return (
		<PageCard
			rounded
			className={ classNames(
				styles.scoreCardWrapper,
				styles.outlinedTile
			) }
			contentClassName={ styles.scoreCard }
		>
			<div className={ styles.scoreMiddle }>
				<span className={ styles.scoreTitle }>
					{ __( 'Performance score' ) }
				</span>
				<div className={ styles.scoreValueRow }>
					<span
						className={ classNames(
							styles.scoreValue,
							rating.valueClass
						) }
					>
						{ score }
					</span>
					<span className={ styles.scoreOutOf }>{ '/ 100' }</span>
				</div>
			</div>
			<span
				className={ classNames( styles.scoreBadge, rating.badgeClass ) }
			>
				<Icon
					size={ 14 }
					strokeWidth={ 1.5 }
					className={ styles.scoreBadgeIcon }
				/>
				{ rating.label }
			</span>
		</PageCard>
	);
}

export default ScoreCard;
