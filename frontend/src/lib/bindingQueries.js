import { queryKeys } from 'lib/queryKeys';

/**
 * The reads a change of what this installation is bound to makes stale — a
 * linked or unlinked domain, a disconnected account, a subscription activated, switched or
 * released here. Each of them moves the domain gate (`AccessGate::domain_linked()`),
 * and with it where the WAF runs (the header's OWASP chips), whether the origin
 * lock is in force, how email is delivered and what the Domain card and the
 * activation banner show. Settings keeps its tabs mounted once opened, so a read
 * left alone keeps showing the old binding beside the new one.
 *
 * Invalidating marks an unobserved query stale and refetches an observed one, so
 * one list serves every case.
 *
 * @return {Array<Array<string>>} query keys
 */
export const bindingQueryKeys = () => [
	queryKeys.installationStatus(),
	queryKeys.domainSettings(),
	queryKeys.cacheState(),
	queryKeys.originLock(),
	queryKeys.notificationSettings(),
	queryKeys.owaspSettings(),
	queryKeys.owaspRulesAll(),
];

/**
 * Re-read everything {@link bindingQueryKeys} names.
 *
 * @param {import('@tanstack/react-query').QueryClient} qc the page's client
 */
export const invalidateBindingQueries = ( qc ) =>
	bindingQueryKeys().forEach( ( queryKey ) =>
		qc.invalidateQueries( { queryKey } )
	);
