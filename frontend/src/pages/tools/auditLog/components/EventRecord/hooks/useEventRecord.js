import { recordJson } from 'lib/auditLog';
import { getCountryName } from 'lib/countries';
import { canManageNetwork } from 'lib/networkScope';
import { useCopyText } from 'hooks/useCopyText';
import { useBlockIpMutation } from '../../../../hooks/useBlockIpApi';

/**
 * Business hook for an open audit record: its fields as the panel shows
 * them, and Copy as JSON, View user and Block IP.
 *
 * @param {Object} record an events-route item
 */
export const useEventRecord = ( record ) => {
	const { copied, handleCopy } = useCopyText( recordJson( record ) );
	const block = useBlockIpMutation();
	const ip = record.actor?.ip;

	return {
		// A sign-in from Login Security's history is numbered in that
		// history, apart from the audit log's own records.
		source:
			'login_attempt' === record.source ? 'login_attempt' : 'action_log',
		request: record.request ?? {},
		// A sign-in from Login Security's history carries no request.
		hasRequest: Boolean( record.request ),
		actor: record.actor ?? null,
		country: record.actor?.country
			? getCountryName( record.actor.country )
			: '',
		// Where a sign-in happened; the other events name their site in the text.
		site: record.site ?? null,
		events: record.events ?? [],
		params: record.params ?? [],
		copied,
		handleCopy,
		// The profile link is the server's, which knows the admin it lives in;
		// it is set only for a record with a user.
		profileUrl: record.actor?.profile_url ?? null,
		canBlockIp: Boolean( ip ) && canManageNetwork(),
		blocking: block.isPending,
		handleBlockIp: () => block.mutate( ip ),
	};
};
