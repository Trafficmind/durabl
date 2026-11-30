import { useMemo } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import {
	BLACKLIST_MODULES,
	CORAZA_MODULE,
	MODULE_ORDER,
	SHARE_DECIMALS,
	conditionLabel,
	moduleLabel,
	ruleGroupLabel,
	skipReasonLabel,
} from '../constants';

const round = ( value ) => Math.round( Number( value ) || 0 );

const points = ( value ) => value.toFixed( SHARE_DECIMALS );

// The row score is the weighted average of the modules.
const totalScoreOf = ( {
	total_weight: weight,
	total_weighted_score: weighted,
} ) => ( weight > 0 ? round( weighted / weight ) : 0 );

/**
 * What a module added to the row score: its weighted score in the score's own
 * scale, rounded so the Score column adds up to the total printed under it.
 *
 * @param {Object} module
 * @param          module.weighted_score
 * @param {number} totalWeight
 */
const shareOf = ( { weighted_score: weighted }, totalWeight ) => {
	if ( ! ( totalWeight > 0 ) ) {
		return 0;
	}

	const factor = 10 ** SHARE_DECIMALS;

	return (
		Math.round( ( ( Number( weighted ) || 0 ) / totalWeight ) * factor ) /
		factor
	);
};

// A module the frontend does not know yet goes after the known ones, still
// ahead of Coraza.
const moduleRank = ( code ) => {
	if ( CORAZA_MODULE === code ) {
		return MODULE_ORDER.length + 1;
	}
	const rank = MODULE_ORDER.indexOf( code );

	return -1 === rank ? MODULE_ORDER.length : rank;
};

const silent = ( module ) =>
	round( module.score ) === 0 && ! ( module.conditions || [] ).length;

// A copy: the details object belongs to the row data. The modules with no
// signal go after the ones that scored (Figma 12120:376185).
const modulesInOrder = ( modules ) =>
	[ ...modules ].sort(
		( a, b ) =>
			Number( silent( a ) ) - Number( silent( b ) ) ||
			moduleRank( a.module ) - moduleRank( b.module )
	);

/**
 * The steps behind a module's points, because the modules combine their signals
 * differently: a blacklist category worth 55 leaves a 45% chance the IP is clean
 * and those chances multiply (55, 30 and 60 give 87, not 145), while the
 * fingerprint modules add up and stop at 100. Coraza has no steps here — its
 * line under Signals already spells the average out.
 *
 * @param {Object} module
 * @return {Array<string>|null} steps, or null when there is nothing to explain
 */
const pointsSteps = ( module ) => {
	const deltas = ( module.conditions || [] )
		.map( ( condition ) => round( condition.delta ) )
		.filter( ( delta ) => delta > 0 );

	if ( ! deltas.length || CORAZA_MODULE === module.module ) {
		return null;
	}

	if ( BLACKLIST_MODULES.includes( module.module ) ) {
		const clean = deltas.reduce(
			( rest, delta ) => rest * ( 1 - delta / 100 ),
			1
		);
		const cleanPercent = points( clean * 100 );

		return [
			...deltas.map( ( delta ) =>
				sprintf(
					/* translators: 1: points a signal added, 2: remaining clean percentage */
					__( '%1$d points → %2$d%% still clean' ),
					delta,
					100 - delta
				)
			),
			sprintf(
				/* translators: 1: the percentages multiplied, 2: the product */
				__( '%1$s = %2$s%% still clean' ),
				deltas.map( ( delta ) => `${ 100 - delta }%` ).join( ' × ' ),
				cleanPercent
			),
			sprintf(
				/* translators: 1: clean percentage, 2: resulting module points */
				__( '100 − %1$s = %2$d points' ),
				cleanPercent,
				round( module.score )
			),
		];
	}

	const sum = deltas.reduce( ( total, delta ) => total + delta, 0 );
	const steps = [
		sprintf(
			/* translators: 1: the signal points added up, 2: the sum */
			__( '%1$s = %2$d points' ),
			deltas.join( ' + ' ),
			sum
		),
	];
	if ( sum > 100 ) {
		steps.push( __( 'capped at 100' ) );
	}

	return steps;
};

const scoreSteps = ( module, totalWeight ) => [
	sprintf(
		/* translators: 1: module points, 2: module weight, 3: weighted score */
		__( '%1$d points × %2$d weight = %3$d' ),
		round( module.score ),
		module.weight,
		round( module.weighted_score )
	),
	sprintf(
		/* translators: 1: weighted score, 2: total weight, 3: the module's share */
		__( '%1$d ÷ %2$d total weight = %3$s' ),
		round( module.weighted_score ),
		totalWeight,
		points( shareOf( module, totalWeight ) )
	),
];

const SEVERITY = {
	CRITICAL: { label: __( 'Critical' ), tone: 'critical' },
	ERROR: { label: __( 'Error' ), tone: 'critical' },
	WARNING: { label: __( 'Warning' ), tone: 'caution' },
	NOTICE: { label: __( 'Notice' ), tone: 'neutral' },
};

/**
 * A rule's severity as a badge, or null for a rule the catalog doesn't cover.
 *
 * @param {Object} rule
 */
const ruleSeverity = ( rule ) => {
	const key = String( rule.severity || '' ).toUpperCase();

	return (
		SEVERITY[ key ] ||
		( key ? { label: rule.severity, tone: 'neutral' } : null )
	);
};

const conditionRow = ( condition ) => ( {
	key: condition.name,
	label: conditionLabel( condition.name ),
	providers: condition.providers?.length
		? condition.providers.join( ', ' )
		: '',
	rules: ( condition.rules || [] ).map( ( rule ) => ( {
		id: rule.id,
		description: rule.description || ruleGroupLabel( rule.id ),
		severity: ruleSeverity( rule ),
		count: `x${ rule.hits }`,
	} ) ),
} );

/**
 * View model for one row's score breakdown.
 *
 * @param {Object} root0
 * @param {Object} root0.details the row's `score_details` payload
 */
export const useScoreDetails = ( { details } ) =>
	useMemo( () => {
		const modules = details?.modules;
		if ( ! modules?.length ) {
			return { isEmpty: true };
		}

		const totalWeight = details.total_weight;
		const ordered = modulesInOrder( modules );

		const rows = ordered.map( ( module ) => {
			const share = shareOf( module, totalWeight );

			return {
				key: module.module,
				label: moduleLabel( module.module ),
				weight: module.weight,
				points: round( module.score ),
				pointsSteps: pointsSteps( module ),
				share: points( share ),
				scoreSteps:
					share > 0 ? scoreSteps( module, totalWeight ) : null,
				conditions: ( module.conditions || [] ).map( conditionRow ),
				muted: silent( module ),
			};
		} );

		return {
			isEmpty: false,
			totalScore: totalScoreOf( details ),
			totalWeight,
			skipReason: details.skip_reason
				? skipReasonLabel( details.skip_reason )
				: '',
			rows,
		};
	}, [ details ] );
