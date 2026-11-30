import { __, sprintf } from 'lib/i18n';

import { CalendarFoldIcon } from 'assets/icons';
import { PageCard } from 'components/PageCard';
import { ProgressBar } from 'components/ProgressBar';
import { useCachingPotential } from './hooks/useCachingPotential';

import styles from './styles.module.css';

/* translators: %d: the share of eligible repeat requests that may be cacheable, in percent. */
const SUBTITLE = __(
	'Up to %d%% of eligible repeat requests may be cacheable'
);
/* translators: %d: the share of eligible pages that can be cached, in percent. */
const HIGHLIGHT = __(
	'Trafficmind can cache up to %d%% of eligible pages, depending on your site content, plugins and traffic patterns.'
);

export const CachingPotential = ( { period } ) => {
	const {
		periodLabel,
		cached,
		origin,
		cachedBar,
		originBar,
		ringBand,
		ringGapBand,
		ringArcs,
	} = useCachingPotential( period );

	return (
		<PageCard
			aria-label={ __( 'Estimated caching potential' ) }
			className={ styles.card }
			contentClassName={ styles.content }
			title={ __( 'Estimated caching potential' ) }
			subtitle={ sprintf( SUBTITLE, cached ) }
			actions={
				periodLabel && (
					<span className={ styles.period }>
						{ periodLabel }
						<CalendarFoldIcon size={ 20 } />
					</span>
				)
			}
		>
			<div className={ styles.body }>
				<div className={ styles.ring }>
					<svg
						width="120"
						height="120"
						viewBox="0 0 120 120"
						className={ styles.ringSvg }
						aria-hidden="true"
					>
						{ /* Figma 10696:258219, 10696:258228, 10696:258239: the
						   drawing, not the label, sets the shares. Painted in
						   this order; each arc overpaints the ones before it. */ }
						<path
							d={ ringArcs.cached }
							strokeWidth={ ringBand }
							className={ styles.ringCached }
						/>
						<path
							d={ ringArcs.origin }
							strokeWidth={ ringGapBand }
							className={ styles.ringGap }
						/>
						<path
							d={ ringArcs.origin }
							strokeWidth={ ringBand }
							className={ styles.ringOrigin }
						/>
						<path
							d={ ringArcs.cachedCapGap }
							strokeWidth={ ringGapBand }
							className={ styles.ringGap }
						/>
						<path
							d={ ringArcs.cachedCap }
							strokeWidth={ ringBand }
							className={ styles.ringCachedCap }
						/>
					</svg>
					<span className={ styles.ringLabel }>
						<span
							className={ styles.ringValue }
						>{ `${ cached }%` }</span>
						<span className={ styles.ringNote }>
							{ __( 'automatic caching' ) }
						</span>
					</span>
				</div>

				<div className={ styles.details }>
					<div className={ styles.share }>
						<div className={ styles.shareHead }>
							<span>{ __( 'Cached (potential)' ) }</span>
							<span>{ `${ cached }%` }</span>
						</div>
						<ProgressBar
							percent={ cachedBar }
							className={ styles.bar }
							fillClassName={ styles.barCached }
						/>
					</div>

					<div className={ styles.share }>
						<div className={ styles.shareHead }>
							<span>{ __( 'Origin and dynamic' ) }</span>
							<span>{ `${ origin }%` }</span>
						</div>
						<ProgressBar
							percent={ originBar }
							className={ styles.bar }
							fillClassName={ styles.barOrigin }
						/>
					</div>
				</div>
			</div>

			<div className={ styles.highlight }>
				<span className={ styles.highlightTitle }>
					{ __( 'High estimated caching potential' ) }
				</span>
				<span className={ styles.highlightText }>
					{ sprintf( HIGHLIGHT, cached ) }
				</span>
			</div>
		</PageCard>
	);
};
