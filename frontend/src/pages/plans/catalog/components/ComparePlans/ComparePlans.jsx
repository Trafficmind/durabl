import classNames from 'classnames';
import { Fragment } from '@wordpress/element';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import { CheckLucideIcon } from 'assets/icons';
import { __ } from 'lib/i18n';
import { COMPARE_SECTIONS, Interval } from '../../../lib/pricing';
import styles from './styles.module.css';

// The first header cell's line, by interval; translated unconditionally (see
// frontend/CLAUDE.md → i18n).
const COST_NOTE = {
	[ Interval.YEAR ]: __( 'Monthly equivalent, billed annually' ),
	[ Interval.MONTH ]: __( 'Monthly price, billed monthly' ),
};

// The design's check: 18px, a 2px stroke in lucide's 24px grid.
const MARK_STROKE = 2;

/**
 * Compare plans (Plans design, Figma 12058:348598): a header row with each
 * plan's price and button, then the features by section, a check where a plan
 * includes one and a dash where it does not. The table is framed inside the
 * card and always fits it (no sideways scroll); the featured plan's column is
 * tinted from the header to the last row.
 *
 * @param {Object}   props
 * @param {string}   props.id       the card's id, which "Compare plans" controls
 * @param {Array}    props.plans    the plan cards' data (`usePlanCatalog`)
 * @param {string}   props.interval an `Interval`
 * @param {boolean}  props.ready    the catalog answered
 * @param {Function} props.onSelect `( plan ) => void`
 */
export const ComparePlans = ( { id, plans, interval, ready, onSelect } ) => (
	<PageCard
		id={ id }
		title={ __( 'Compare plans' ) }
		subtitle={ __( 'Compare included features and billing terms' ) }
		rounded
		className={ styles.card }
	>
		{ /* One column per plan sold (Premium is left out where the panel has
		     no bundle): the design's `290px repeat( 4, minmax( 0, 1fr ) )`,
		     which always fits the card, so the table never scrolls. */ }
		<div
			className={ styles.table }
			role="table"
			style={ { '--plan-columns': plans.length } }
		>
			<div className={ styles.row } role="row">
				<div
					className={ classNames( styles.cell, styles.corner ) }
					role="columnheader"
				>
					<b>{ __( 'Plan features' ) }</b>
					<span className={ styles.costNote }>
						{ COST_NOTE[ interval ] }
					</span>
				</div>
				{ plans.map( ( plan ) => (
					<div
						key={ plan.key }
						className={ classNames(
							styles.cell,
							styles.head,
							plan.featured && styles.highlight
						) }
						role="columnheader"
					>
						<div className={ styles.name }>
							<b>{ plan.name }</b>
							<span>{ plan.headline }</span>
						</div>
						<div className={ styles.buy }>
							<div className={ styles.price }>
								<b>{ plan.price }</b>
								{ plan.was && (
									<s className={ styles.was }>{ plan.was }</s>
								) }
								<span>{ __( '/ month' ) }</span>
							</div>
							<Button
								size="sm"
								tone={ plan.ctaTone }
								look={ plan.ctaLook }
								className={ styles.cta }
								disabled={ ! ready || plan.held }
								onClick={ () => onSelect( plan.key ) }
							>
								{ plan.cta }
							</Button>
						</div>
					</div>
				) ) }
			</div>
			{ COMPARE_SECTIONS.map( ( section ) => (
				<Fragment key={ section.title }>
					{ /* One cell across the table, tinted under every column. */ }
					<div className={ styles.row } role="row">
						<div
							className={ classNames(
								styles.cell,
								styles.section
							) }
							role="rowheader"
							aria-colspan={ plans.length + 1 }
						>
							{ section.title }
						</div>
					</div>
					{ section.rows.map( ( row ) => (
						<div
							key={ row.label }
							className={ styles.row }
							role="row"
						>
							<div
								className={ classNames(
									styles.cell,
									styles.label
								) }
								role="rowheader"
							>
								{ row.label }
							</div>
							{ plans.map( ( plan ) => (
								<div
									key={ plan.key }
									className={ classNames(
										styles.cell,
										plan.featured && styles.highlight
									) }
									role="cell"
								>
									<Mark
										included={ row.plans.includes(
											plan.key
										) }
										value={ row.value }
									/>
								</div>
							) ) }
						</div>
					) ) }
				</Fragment>
			) ) }
		</div>
	</PageCard>
);

const Mark = ( { included, value } ) => {
	if ( ! included ) {
		return (
			<span
				className={ styles.dash }
				role="img"
				aria-label={ __( 'Not included' ) }
			/>
		);
	}
	if ( value ) {
		return value;
	}
	return (
		<CheckLucideIcon
			size={ 18 }
			strokeWidth={ MARK_STROKE }
			className={ styles.check }
			role="img"
			aria-label={ __( 'Included' ) }
		/>
	);
};
