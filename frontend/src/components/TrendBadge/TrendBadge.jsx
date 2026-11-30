import classNames from 'classnames';
import { TrendArrowIcon } from 'assets/icons';
import { TREND_DIRECTION } from 'constants/trends';
import { token } from 'lib/colors';
import { wholeTrend } from 'lib/trend';
import s from './styles.module.css';

/**
 * Arrow + vs-previous-period percent: green for up, red for down, grey
 * (up-arrow glyph, neutral colour) for 'same'. Renders nothing when there's
 * no trend yet, or when `hideSame` is true and direction is 'same'. The percent
 * is a whole one, and a change that rounds to 0% draws as 'same'
 * (`lib/trend` → `wholeTrend()`).
 *
 * `size="lg"` is the newer KPI tiles' row (Figma 10914:83459, Crawl Control): a
 * 20px arrow set straight against the figure, both on one 20px line, where the
 * default puts an 18px arrow 2px from a 17px line.
 *
 * @param {Object}    props
 * @param {?Object}   props.trend      `{ direction: 'up'|'down'|'same', percent: number }`
 * @param {boolean}   [props.hideSame] When true, hide the badge for 'same' trends.
 * @param {'md'|'lg'} [props.size]     Arrow size and spacing (default 'md').
 */
export const TrendBadge = ( { trend, hideSame = false, size = 'md' } ) => {
	if ( ! trend ) {
		return null;
	}

	const { direction, percent } = wholeTrend( trend );
	const isSame = direction === TREND_DIRECTION.SAME;

	if ( hideSame && isSame ) {
		return null;
	}

	const isUp = direction === TREND_DIRECTION.UP;
	const large = size === 'lg';

	return (
		<div className={ classNames( s.badge, large && s.lg ) }>
			<TrendArrowIcon
				direction={ isUp || isSame ? 'up' : 'down' }
				color={ isSame ? token( 'icon-secondary' ) : undefined }
				size={ large ? 20 : 18 }
				// Figma's 1.3px stroke at 20px, in the glyph's 18-unit box.
				strokeWidth={ large ? 1.17 : undefined }
			/>
			<span
				className={ classNames( s.percent, {
					[ s.percentUp ]: isUp,
					[ s.percentDown ]: ! isUp && ! isSame,
					[ s.percentSame ]: isSame,
				} ) }
			>
				{ percent }%
			</span>
		</div>
	);
};
