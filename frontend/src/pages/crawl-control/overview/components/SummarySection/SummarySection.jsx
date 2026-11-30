import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';
import radius from '../../../common/cardRadius.module.css';
import { useSummarySection } from './hooks/useSummarySection';

import s from './styles.module.css';

/**
 * Overview "Summary" (Figma): two boxes of label | value rows — this period's
 * crawler activity on the left, where it went on the right. The rows and when
 * the empty block stands in for them are `hooks/summaryRows.js`.
 * @param {Object} props See `summaryView()`.
 */
const SummarySection = ( props ) => {
	const { cards, showsEmpty, emptyLabel } = useSummarySection( props );

	return (
		// No rule under the title (Figma).
		<PageCard
			title={ __( 'Summary' ) }
			subtitle={ __( 'Review AI crawler activity on your site' ) }
			divided={ false }
			// 16px corners (Figma); the two tiles inside keep 12px.
			className={ radius.card }
		>
			{ showsEmpty ? (
				<NoData
					height={ 128 }
					isLoading={ props.isLoading }
					unavailable={ props.unavailable }
					label={ emptyLabel }
				/>
			) : (
				<div className={ s.cardRow }>
					{ cards.map( ( rows, i ) => (
						<SummaryCard key={ i } rows={ rows } />
					) ) }
				</div>
			) }
		</PageCard>
	);
};

export default SummarySection;

// 12px padding, 26px rows 12px apart (Figma: 128px box for three rows), each
// icon 18px in a 26px tinted container. The box is a bordered surface, not a
// PageCard: Figma draws it flat inside the Summary card, where a PageCard
// would raise a card inside a card. It is one grid of label cells (icon +
// label) and values, as Figma builds it, so the value column hugs its longest
// value and every value in the box starts on the same line.
const SummaryCard = ( { rows } ) => (
	<div className={ s.card }>
		{ rows.map( ( { icon: Icon, iconProps, label, value } ) => (
			<div key={ label } className={ s.row }>
				<span className={ s.rowLabelCell }>
					<span
						className={ classNames(
							s.rowIcon,
							iconProps?.variant === 'error' && s.rowIconError
						) }
					>
						<Icon size={ 18 } { ...iconProps } />
					</span>
					<TruncatedLabel
						bare
						className={ s.rowLabel }
						text={ label }
					/>
				</span>
				<TruncatedLabel bare className={ s.rowValue } text={ value } />
			</div>
		) ) }
	</div>
);
