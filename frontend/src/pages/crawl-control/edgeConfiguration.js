import { __ } from 'lib/i18n';

// Keyed by Service\AICrawlersService::EDGE_*; an unknown state disables the control.
const NOTES = {
	requires_connection: null,
	pending_proxy: __(
		'This free edge preference can be saved now. It applies only to domains whose traffic is proxied through Trafficmind.'
	),
	partial_proxy: __(
		'This free edge preference applies to proxied domains. Other sites keep their current behavior until their traffic is proxied through Trafficmind.'
	),
	unknown_coverage: __(
		'This free edge preference can be saved, but current proxy coverage could not be confirmed. It applies only where traffic is proxied through Trafficmind.'
	),
	active: __(
		'This free feature is configured at the edge for domains whose traffic is proxied through Trafficmind'
	),
};

// Managed robots.txt also works without the edge: until a host is proxied,
// Durabl adds the lines to the robots.txt WordPress serves.
const ROBOTS_LOCAL_STATES = [
	'requires_connection',
	'pending_proxy',
	'partial_proxy',
	'unknown_coverage',
];

/**
 * Derive a confirmed edge preference independently of the report source.
 * A failed or in-flight read must not expose an earlier answer as current.
 * The one exception is the re-read the control's own save waits for
 * (`saving`): until it lands, the answer the switch was saved from stays,
 * so the switch moves from the old position to the new one rather than
 * through the unknown middle, and its notes do not blink.
 *
 * @param {Object}  query          TanStack configuration query.
 * @param {string}  field          Boolean preference field in the API envelope.
 * @param {Array}   localStates    States the plugin itself serves; each is configurable.
 * @param {Object}  [options]
 * @param {boolean} options.saving The control's own save is pending, re-read included.
 * @return {Object} Confirmed value, write availability and prerequisite copy.
 */
export const crawlEdgeConfiguration = (
	query,
	field,
	localStates = [],
	{ saving = false } = {}
) => {
	const refreshing = query.isFetching && ! ( saving && query.data );
	const readable = ! (
		query.isLoading ||
		query.isPending ||
		refreshing ||
		query.isError
	);
	const payload = readable ? query.data?.data : null;
	const state = payload?.edge_configuration?.state;
	const supported =
		typeof state === 'string' &&
		Object.prototype.hasOwnProperty.call( NOTES, state );
	const local = localStates.includes( state );
	const configurable =
		supported && ( local || state !== 'requires_connection' );
	const value =
		configurable && typeof payload?.[ field ] === 'boolean'
			? payload[ field ]
			: null;

	return {
		value,
		unknown: value === null,
		disabled: value === null,
		note: supported
			? NOTES[ state ]
			: __(
					'Could not confirm the edge configuration. Wait for a successful refresh before changing this setting.'
			  ),
	};
};

/**
 * Managed robots.txt: configurable without the edge, plus, where the edge does not
 * serve every site, whether a physical robots.txt keeps Durabl out and whether
 * WordPress serves no robots.txt here for Durabl to extend.
 *
 * @param {Object} query     TanStack `/ai-crawlers/robots/status` query.
 * @param {Object} [options] {@see crawlEdgeConfiguration}'s `saving`.
 * @return {Object} {@see crawlEdgeConfiguration} result with `physicalFile` and `notServed`.
 */
export const robotsConfiguration = ( query, options ) => {
	const policy = crawlEdgeConfiguration(
		query,
		'is_robots_used',
		ROBOTS_LOCAL_STATES,
		options
	);
	const payload = policy.unknown ? null : query.data.data;
	const local = payload?.edge_configuration.state !== 'active';

	return {
		...policy,
		physicalFile: local && payload?.physical_file === true,
		notServed: local && payload?.virtual_served === false,
	};
};
