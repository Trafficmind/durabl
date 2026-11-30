import { http } from './http';

const R = '/onboarding';

/**
 * The Dashboard's first-run checklist: `{ dismissed, complete, steps[], running }`.
 * Network-scoped on every verb, like the Dashboard it is rendered on.
 */
export const getOnboarding = () => http.get( R );

/**
 * Close (`true`) or reopen (`false`) the card. Answers with the full status.
 *
 * @param {boolean} dismissed
 */
export const updateOnboardingDismissed = ( dismissed ) =>
	http.put( R, { dismissed } );
