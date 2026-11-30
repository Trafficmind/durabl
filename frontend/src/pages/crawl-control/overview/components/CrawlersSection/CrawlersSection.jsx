import { __ } from 'lib/i18n';
import classNames from 'classnames';

import { ChevronRightIcon, TrendArrowIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { NoData } from 'components/NoData';
import { wholeTrend } from 'lib/trend';
import { formatNumberShort, token } from 'lib/utils';
import { TREND_DIRECTION } from '../../../constants';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';

import s from './styles.module.css';

const CrawlersSection = ( {
	crawlersSummary,
	isLoading,
	onArrowClick,
	onCardClick,
	unavailable,
} ) => (
	<PageCard
		unavailable={ unavailable }
		hasData={ crawlersSummary.length > 0 }
		title={ __( 'Crawlers' ) }
		subtitle={ __(
			'See which AI crawlers visited and how many requests they sent'
		) }
		// No rule under the title (Figma).
		divided={ false }
		// Figma 2490:5504: a grey 15/20 link, a 20px chevron 4px after it.
		actions={
			<Button
				variant="mutedLink"
				className={ s.viewAll }
				trailingIcon={ <ChevronRightIcon aria-hidden="true" /> }
				onClick={ onArrowClick }
			>
				{ __( 'View all' ) }
			</Button>
		}
		contentClassName={ classNames(
			s.cardGrid,
			// One column whenever the empty-state renders, loading included,
			// so the message is centred across the card, not in column one.
			( isLoading || crawlersSummary.length === 0 ) && s.noDataContainer
		) }
	>
		{ isLoading || crawlersSummary.length === 0 ? (
			// Treat "loading" as "no data yet" and show the shared empty-state
			// (same as SummarySection), sized to the full grid so the block is
			// the same height with or without data — no collapse, no jump.
			<NoData height={ 330 } unavailable={ unavailable } />
		) : (
			crawlersSummary.map( ( cs ) => (
				<CrawlerCard
					key={ cs.company }
					cs={ cs }
					onClick={ () => onCardClick?.( cs.company ) }
				/>
			) )
		) }
	</PageCard>
);

export default CrawlersSection;

const CrawlerCard = ( { cs, onClick } ) => {
	const crawlers = Array.isArray( cs.crawlers ) ? cs.crawlers : [];
	const topCrawler = crawlers
		.slice()
		.sort( ( a, b ) => b.total_requests - a.total_requests )[ 0 ];

	return (
		// A bordered surface, not a PageCard: Figma (2490:5248) draws it flat
		// inside the Crawlers card, where a PageCard would raise a card inside
		// a card. The name is body text with the chips 8px below it.
		<div
			className={ s.card }
			role="button"
			tabIndex={ 0 }
			onClick={ onClick }
			onKeyDown={ ( event ) => {
				if ( event.key === 'Enter' || event.key === ' ' ) {
					event.preventDefault();
					onClick?.();
				}
			} }
		>
			<div className={ s.nameBlock }>
				<TruncatedLabel
					bare
					as="h3"
					className={ s.companyName }
					text={ cs.company }
				/>
				<div className={ s.badgeRow }>
					{ topCrawler && (
						<TruncatedLabel
							bare
							className={ s.crawlerBadge }
							text={ topCrawler.name }
						/>
					) }
					{ crawlers.length > 1 && (
						<span className={ s.crawlerBadge }>
							{ `+${ crawlers.length - 1 }` }
						</span>
					) }
				</div>
			</div>
			<div className={ s.statBlock }>
				<p className={ s.statLabel }>{ __( 'Allowed requests' ) }</p>
				<div className={ s.valueRow }>
					<span className={ s.statValue }>
						{ formatNumberShort( cs.success_requests ) }
					</span>
					<CrawlerTrend trend={ cs.trend_success } />
				</div>
			</div>
		</div>
	);
};

// This design's trend reads accent-blue in both directions (unlike the
// green/red TrendBadge); the percent is a whole one, as the badge's is, and a
// change that rounds to 0% draws nothing.
const CrawlerTrend = ( { trend } ) => {
	if ( ! trend ) {
		return null;
	}
	const { direction, percent } = wholeTrend( trend );
	if ( direction === TREND_DIRECTION.SAME ) {
		return null;
	}
	const isUp = direction === TREND_DIRECTION.UP;
	return (
		<span className={ s.trend }>
			<TrendArrowIcon
				direction={ isUp ? 'up' : 'down' }
				color={ token( 'icon-accent' ) }
				size={ 18 }
			/>
			<span className={ s.trendPercent }>{ percent }%</span>
		</span>
	);
};
