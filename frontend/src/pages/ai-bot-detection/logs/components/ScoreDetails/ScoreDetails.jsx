import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { Badge, BadgeTones } from 'components/Badge';
import { useScoreDetails } from './hooks/useScoreDetails';
import s from './styles.module.css';

/**
 * A number that explains itself, marked by a dotted underline. The tooltip is
 * pure CSS (no portal) so it survives inside a Shadow-DOM root, and the span is
 * focusable so a keyboard — and a tap on a touch device, which never hovers —
 * opens it too.
 *
 * @param {Object}        root0
 * @param {Array<string>} [root0.steps]
 * @param {Node}          root0.children
 */
const WithSteps = ( { steps, children } ) => {
	if ( ! steps?.length ) {
		return children;
	}

	return (
		<span className={ s.explained } tabIndex={ 0 } role="button">
			{ children }
			<span className={ s.mathTooltip } role="tooltip">
				{ /* Index keys: the steps are a fixed ordered list, and two of
				     them can read identically (two signals worth the same). */ }
				{ steps.map( ( step, index ) => (
					<span key={ index } className={ s.mathStep }>
						{ step }
					</span>
				) ) }
			</span>
		</span>
	);
};

const SEVERITY_TONE = {
	critical: BadgeTones.CRITICAL,
	caution: BadgeTones.CAUTION,
	neutral: BadgeTones.SILVER,
};

/**
 * The OWASP rules behind a Coraza condition, most frequent first, in a tinted
 * box under the signal: the rule id, what it caught, its severity and its hits.
 * These add up to the window's anomaly points, not to the condition's delta.
 *
 * @param {Object} root0
 * @param {Array}  root0.rules
 */
const Rules = ( { rules } ) => (
	<ul className={ s.rules } aria-label={ __( 'Anomaly points by rule' ) }>
		{ rules.map( ( rule ) => (
			<li key={ rule.id } className={ s.rule }>
				<span className={ s.ruleId }>{ rule.id }</span>
				<span className={ s.ruleDescription }>
					{ rule.description }
				</span>
				{ rule.severity && (
					<Badge tone={ SEVERITY_TONE[ rule.severity.tone ] }>
						{ rule.severity.label }
					</Badge>
				) }
				<span className={ s.ruleCount }>{ rule.count }</span>
			</li>
		) ) }
	</ul>
);

const Conditions = ( { conditions } ) => {
	if ( ! conditions.length ) {
		return __( 'No signals' );
	}

	return (
		<ul className={ s.conditions }>
			{ conditions.map( ( condition ) => (
				<li key={ condition.key } className={ s.conditionItem }>
					<span>
						{ condition.label }
						{ condition.providers && ` — ${ condition.providers }` }
					</span>
					{ condition.rules.length > 0 && (
						<Rules rules={ condition.rules } />
					) }
				</li>
			) ) }
		</ul>
	);
};

const HEADERS = [
	{ key: 'module', label: __( 'Module' ) },
	{ key: 'signals', label: __( 'Signals' ) },
	{ key: 'points', label: __( 'Points' ), numeric: true },
	{ key: 'weight', label: __( 'Weight' ), numeric: true },
	{ key: 'score', label: __( 'Score' ), numeric: true },
];

/**
 * The score breakdown of one bot detection log row, rendered under it when the
 * row is expanded (Figma 12120:376181): a card headed by the row's score and
 * total weight, then the modules that scored it with the signals behind each.
 *
 * @param {Object} root0
 * @param {Object} root0.details the row's `score_details` payload
 */
const ScoreDetails = ( { details } ) => {
	const { isEmpty, totalScore, totalWeight, skipReason, rows } =
		useScoreDetails( { details } );

	if ( isEmpty ) {
		return null;
	}

	return (
		<section className={ s.card }>
			<div className={ s.head }>
				<h2 className={ s.title }>{ __( 'Score breakdown' ) }</h2>
				<span className={ s.summary }>
					{ sprintf(
						/* translators: 1: the row's score, 2: the total weight of the modules */
						__( 'Score %1$s / 100 · Total weight %2$s' ),
						totalScore,
						totalWeight
					) }
				</span>
			</div>

			{ skipReason && (
				<p className={ s.skip }>
					<span className={ s.skipLabel }>
						{ __( 'No action because' ) }
					</span>
					{ skipReason }
				</p>
			) }

			<div
				className={ s.grid }
				role="table"
				aria-label={ __( 'Score breakdown' ) }
			>
				<div className={ s.row } role="row">
					{ HEADERS.map( ( header ) => (
						<span
							key={ header.key }
							role="columnheader"
							className={ classNames(
								s.cell,
								s.headCell,
								header.numeric && s.numeric
							) }
						>
							{ header.label }
						</span>
					) ) }
				</div>
				{ rows.map( ( row ) => (
					<div
						key={ row.key }
						className={ classNames( s.row, row.muted && s.muted ) }
						role="row"
						data-row={ row.key }
					>
						<span role="cell" className={ s.cell }>
							{ row.label }
						</span>
						<span
							role="cell"
							className={ classNames( s.cell, s.signals ) }
						>
							<Conditions conditions={ row.conditions } />
						</span>
						<span
							role="cell"
							className={ classNames( s.cell, s.numeric ) }
						>
							<WithSteps steps={ row.pointsSteps }>
								{ row.points }
							</WithSteps>
						</span>
						<span
							role="cell"
							className={ classNames( s.cell, s.numeric ) }
						>
							{ row.weight }
						</span>
						<span
							role="cell"
							className={ classNames( s.cell, s.numeric ) }
						>
							<WithSteps steps={ row.scoreSteps }>
								{ row.muted ? row.share : `+${ row.share }` }
							</WithSteps>
						</span>
					</div>
				) ) }
			</div>
		</section>
	);
};

export default ScoreDetails;
