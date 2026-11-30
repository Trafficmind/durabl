import { __, _n, sprintf } from 'lib/i18n';
import { LockClosedIcon, VerdictCheckIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { PremiumCard } from '../PremiumCard';
import { ProviderMark } from '../ProviderMark';
import { PillTone } from './pillTone';
import styles from '../../scan.module.css';

// How many of a row's pills are drawn before the rest fold into "+N".
const MAX_PILLS = 2;

const PILL_BADGE_TONE = {
	[ PillTone.CRITICAL ]: BadgeTones.CRITICAL_SURFACE,
	[ PillTone.CAUTION ]: BadgeTones.CAUTION_SURFACE,
	[ PillTone.NEUTRAL ]: BadgeTones.SILVER,
};

// The off state's copy, translated once (frontend/CLAUDE.md → i18n).
const OFF_TEXT = {
	empty: __( 'Checks are off' ),
	note: __(
		'These checks run only with Site reputation checks turned on under Settings → Privacy and data'
	),
};

/**
 * A row's verdict pills (Figma 12580:180965): the first {@link MAX_PILLS}, then
 * one grey "+N" for the rest. The "+N" takes keyboard focus and shows the rest
 * in a CSS tooltip on hover and on focus (no portal, so it stays in the shadow
 * root; a tap focuses it on touch screens), and its accessible name says how
 * many more categories there are and which.
 *
 * @param {Object} root0
 * @param {Array}  root0.pills `{ label, tone }` from the projection.
 */
const RowPills = ( { pills } ) => {
	const rest = pills.slice( MAX_PILLS );
	const restText = rest.map( ( pill ) => pill.label ).join( ', ' );
	return (
		<span className={ styles.repPills }>
			{ pills.slice( 0, MAX_PILLS ).map( ( pill ) => (
				<Badge key={ pill.label } tone={ PILL_BADGE_TONE[ pill.tone ] }>
					{ pill.label }
				</Badge>
			) ) }
			{ rest.length > 0 && (
				<span
					className={ styles.repPillMore }
					// eslint-disable-next-line jsx-a11y/no-noninteractive-tabindex -- the only route to the folded categories for a keyboard.
					tabIndex={ 0 }
					role="img"
					aria-label={ sprintf(
						/* translators: 1: number of categories not shown, 2: their names, comma-separated. */
						_n(
							'%1$d more category: %2$s',
							'%1$d more categories: %2$s',
							rest.length
						),
						rest.length,
						restText
					) }
				>
					<Badge tone={ BadgeTones.SILVER }>
						{ `+${ rest.length }` }
					</Badge>
					<span
						className={ styles.repPillMoreTip }
						aria-hidden="true"
					>
						{ restText }
					</span>
				</span>
			) }
		</span>
	);
};

/**
 * Domain reputation / Server IP reputation body (Figma 12580:180965 /
 * 12745:215486): one row per reputation provider — its mark, its name and its
 * verdict: a green check when clean, red category pills when listed, an amber
 * "Matched, no penalty" for a match without a penalty, a grey "Couldn't check" when the
 * provider gave no answer, or an empty circle while it has not been checked yet.
 *
 * Both reputation checks are free on every plan (TM-2948), so the
 * `PremiumCard` shell is always drawn unlocked, never with the Premium badge
 * or the upgrade overlay.
 *
 * @param {Object}    root0
 * @param {string}    root0.title
 * @param {Array}     root0.rows          `{ id?, name, tone, pills }` from the
 *                                        projection; `id` only on Domain rows.
 * @param {*}         [root0.footer]      Drawn under the rows (Domain Status's
 *                                        upgrade note).
 * @param {boolean}   [root0.unavailable] With no rows: the shown run tried the
 *                                        check and got no result, so the card
 *                                        says "Could not check" instead of
 *                                        "Not scanned yet".
 * @param {boolean}   [root0.off]         The checks do not run without their
 *                                        consent: every provider is padlocked
 *                                        and the note replaces the footer.
 * @param {?Function} [root0.onEnable]    Opens the consent in Settings; offered
 *                                        only to someone who can turn it on.
 * @param {*}         [root0.bottom]      Drawn at the foot of the card whatever
 *                                        the checks show (Server IP's firewall
 *                                        threat intelligence).
 */
export const ReputationCard = ( {
	title,
	rows,
	unavailable = false,
	footer = null,
	off = false,
	onEnable = null,
	bottom = null,
} ) => {
	// No rows: either no run has checked yet, or the shown run tried and got
	// no result (the call failed, so no snapshot was written).
	const emptyText = {
		none: __( 'Not scanned yet' ),
		failed: __( 'The site reputation check could not be completed' ),
	};
	// A row with a verdict to name draws pills; the marks are a clean
	// provider, one not checked yet (an empty circle) and one the plan does
	// not cover.
	const markLabel = {
		clean: __( 'Clean' ),
		pending: __( 'Not checked yet' ),
		locked: __( 'Available on a paid plan' ),
		off: OFF_TEXT.empty,
	};
	const shownRows = off
		? rows.map( ( row ) => ( { ...row, pills: [], tone: 'off' } ) )
		: rows;

	return (
		<PremiumCard title={ title } className={ styles.repCard } isPremium>
			<div className={ styles.repBody }>
				{ shownRows.length > 0 && (
					<ul className={ styles.repList }>
						{ shownRows.map( ( row ) => (
							<li
								key={ row.name }
								className={ styles.repRow }
								data-tone={ row.tone }
							>
								<ProviderMark id={ row.id } name={ row.name } />
								<div className={ styles.repText }>
									<TruncatedLabel
										bare
										className={ styles.repName }
										text={ row.name }
									/>
								</div>
								{ row.pills?.length > 0 ? (
									<RowPills pills={ row.pills } />
								) : (
									<span
										className={ styles.repVerdict }
										data-tone={ row.tone }
										role={
											markLabel[ row.tone ]
												? 'img'
												: undefined
										}
										aria-label={ markLabel[ row.tone ] }
									>
										{ row.tone === 'clean' && (
											<VerdictCheckIcon />
										) }
										{ ( row.tone === 'locked' ||
											row.tone === 'off' ) && (
											<LockClosedIcon
												size={ 20 }
												strokeWidth={ 0.78 }
											/>
										) }
									</span>
								) }
							</li>
						) ) }
					</ul>
				) }
				{ off && 0 === shownRows.length && (
					<span className={ styles.repEmpty }>
						{ OFF_TEXT.empty }
					</span>
				) }
				{ off && (
					<div className={ styles.repUpsell }>
						<span className={ styles.repUpsellText }>
							{ OFF_TEXT.note }
						</span>
						{ onEnable && (
							<Button
								className={ styles.repUpsellAction }
								onClick={ onEnable }
							>
								{ __( 'Turn On in Settings' ) }
							</Button>
						) }
					</div>
				) }
				{ ! off && 0 === rows.length && (
					<span className={ styles.repEmpty }>
						{ emptyText[ unavailable ? 'failed' : 'none' ] }
					</span>
				) }
				{ ! off && footer }
				{ bottom }
			</div>
		</PremiumCard>
	);
};
