import classNames from 'classnames';
import { CircleAlertIcon, CircleInfoIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { errorMessage, isEntitlementError } from 'lib/apiError';
import { __ } from 'lib/i18n';
import styles from './styles.module.css';

const VARIANT_CLASSES = {
	danger: styles.danger,
	warning: styles.warning,
};

/**
 * The glyph each variant leads with. Both are circles so the two blocks read as
 * one family; the danger one is the round "i" the design specifies, which says
 * *here is why* rather than *something is about to go wrong* — by the time this
 * banner renders the failure has already happened and the sentence beside it is
 * the whole point. `currentColor` is deliberate: the variant class owns the
 * colour, so the icon can never drift from the text next to it.
 */
const VARIANT_ICONS = {
	danger: CircleInfoIcon,
	warning: CircleAlertIcon,
};

/**
 * The live-region politeness each variant earns, which is not the same answer
 * for both. `danger` reports something that just failed — an event, worth
 * interrupting for. `warning` describes a standing state (a locked form, a
 * paused job) that is usually already on screen at first paint, where an
 * assertive region would announce the same sentence on every page load; it is
 * still a live region, because the state can also arrive mid-session (a scan
 * starting under the user), but a polite one that waits for a pause.
 */
const VARIANT_ROLES = {
	danger: 'alert',
	warning: 'status',
};

/**
 * Shared notice banner — the one error/caution surface in the app. Accepts
 * either an `error` (a failed query's/mutation's error, or a string) or plain
 * `message` text, and renders nothing when neither resolves to text.
 *
 * **One sentence, deliberately.** An earlier version took an array and stacked a
 * line per message; with every read on a page failing that is a twelve-line wall
 * of near-identical text where one line said everything. A caller holding
 * several failures picks the one worth printing — see `components/PageErrorBanner`.
 *
 * Two things it reads off the error rather than being told:
 *
 * - **The text**, through `lib/apiError` → `errorMessage()`, so an error that
 *   did not come through the backend's taxonomy shows one fixed sentence
 *   instead of whatever text it carried. A caller that already has its own
 *   copy passes `message` and keeps full control.
 * - **The colour**, when the caller names none: an `entitlement` refusal (402)
 *   is not a failure — nothing about the request was wrong, the plan simply
 *   does not include it — so it reads as a `warning`, next to whichever upsell
 *   the screen offers, rather than as a red error. The glyph follows the tone,
 *   never the caller's `variant`, so icon and colour cannot drift apart.
 *
 * @param {Object}             root0
 * @param {any}                [root0.error]     error to describe
 * @param {string}             [root0.message]   message text, taking precedence
 * @param {'danger'|'warning'} [root0.variant]   colour block; derived when omitted
 * @param {boolean}            [root0.flush]     drop the outer margin where the
 *                                               parent already spaces its children
 * @param {Function}           [root0.onRetry]   renders a Retry button when given
 * @param {string}             [root0.className]
 */
const ErrorBanner = ( {
	error,
	message,
	variant,
	flush = false,
	onRetry,
	className,
} ) => {
	const text = message || errorMessage( error );

	if ( ! text ) {
		return null;
	}

	const tone =
		variant ?? ( isEntitlementError( error ) ? 'warning' : 'danger' );
	const Icon = VARIANT_ICONS[ tone ] ?? VARIANT_ICONS.danger;

	return (
		<div
			role={ VARIANT_ROLES[ tone ] ?? VARIANT_ROLES.danger }
			className={ classNames(
				styles.banner,
				VARIANT_CLASSES[ tone ] ?? VARIANT_CLASSES.danger,
				flush && styles.flush,
				className
			) }
		>
			<Icon size={ 18 } className={ styles.icon } aria-hidden="true" />
			<div className={ styles.body }>
				<span>{ text }</span>
				{ onRetry && (
					<div className={ styles.retry }>
						<Button variant="dangerSubtle" onClick={ onRetry }>
							{ __( 'Retry' ) }
						</Button>
					</div>
				) }
			</div>
		</div>
	);
};

export default ErrorBanner;
