/**
 * The activation banner's decisions on Settings → General, pure so they are
 * tested without a render: which of its four steps are done and which one is
 * next. Once all four are done the banner is gone.
 *
 * The order is the one the backend allows: linking a domain needs the
 * `edge` capability (`POST /domain-settings` is gated on it), so the domain
 * comes after the plan that grants it. A linked domain is not the end of the
 * setup: the edge serves the site only once the zone's nameservers and a
 * proxied record are both in place (`assigned`), and the last step waits for
 * that.
 */

export const ActivationSteps = {
	CONNECT: 'connect',
	ACTIVATE: 'activate',
	DOMAIN: 'domain',
	ROUTE: 'route',
};

export const StepStates = {
	DONE: 'done',
	CURRENT: 'current',
	PENDING: 'pending',
};

const ORDER = [
	ActivationSteps.CONNECT,
	ActivationSteps.ACTIVATE,
	ActivationSteps.DOMAIN,
	ActivationSteps.ROUTE,
];

/**
 * An account that is connected but no longer usable — its token rejected, or
 * the panel flagging a domain conflict or suspicious activity — has the connect
 * step to do again (`reconnect`), and nothing after it counts as done until it
 * is: a checkout or a licence key sent with that token would be refused.
 *
 * @param {Object}  facts
 * @param {boolean} facts.connected   the Trafficmind account is connected
 * @param {boolean} [facts.reconnect] the connection needs a reconnect
 * @param {boolean} facts.edge        the `edge` capability is granted
 * @param {boolean} facts.zoneBound   a domain is linked (a zone is bound)
 * @param {boolean} [facts.assigned]  the edge serves the linked domain
 *                                    (`assigned`)
 * @return {{steps: Array<{key: string, state: string}>, current: string|null, complete: boolean, reconnect: boolean}}
 *   the banner's state
 */
export const activationProgress = ( {
	connected,
	reconnect = false,
	edge,
	zoneBound,
	assigned = false,
} ) => {
	const usable = Boolean( connected ) && ! reconnect;
	const done = {
		[ ActivationSteps.CONNECT ]: usable,
		[ ActivationSteps.ACTIVATE ]: usable && Boolean( edge ),
		[ ActivationSteps.DOMAIN ]: usable && Boolean( zoneBound ),
		[ ActivationSteps.ROUTE ]:
			usable && Boolean( zoneBound ) && Boolean( assigned ),
	};
	const current = ORDER.find( ( key ) => ! done[ key ] ) ?? null;
	const complete = null === current;

	return {
		steps: ORDER.map( ( key ) => ( {
			key,
			state:
				( done[ key ] && StepStates.DONE ) ||
				( key === current ? StepStates.CURRENT : StepStates.PENDING ),
		} ) ),
		current,
		complete,
		reconnect: Boolean( connected ) && Boolean( reconnect ),
	};
};

/**
 * Which label a step shows: its state's, except the current connect step of a
 * connection that needs a reconnect, which asks for that instead.
 *
 * @param {{key: string, state: string}} step      one of `activationProgress()`'s steps
 * @param {boolean}                      reconnect the connection needs a reconnect
 * @return {string} a `StepStates` value, or `reconnect`
 */
export const stepTextKey = ( step, reconnect ) =>
	( reconnect &&
		ActivationSteps.CONNECT === step.key &&
		StepStates.CURRENT === step.state &&
		'reconnect' ) ||
	step.state;
