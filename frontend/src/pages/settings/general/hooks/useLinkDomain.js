import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { useLinkDomainMutation } from './useDomainApi';

/**
 * Whether a link's answer reports a host the panel did not put behind the edge
 * (`host_record: 'missing'`): it resolves through another record in the zone,
 * or has no address to forward to yet.
 *
 * @param {?Object} fresh `POST /domain-settings` answer
 * @return {boolean} the host has no proxy record of its own
 */
export const hostRecordMissing = ( fresh ) => 'missing' === fresh?.host_record;

/**
 * Whether a link's answer reports that the panel left the host's record alone
 * (`host_record: 'skipped'`): the account may not write DNS records, so the host
 * was linked but not put behind the edge.
 *
 * @param {?Object} fresh `POST /domain-settings` answer
 * @return {boolean} the account's DNS permissions kept the record from being written
 */
export const hostRecordSkipped = ( fresh ) => 'skipped' === fresh?.host_record;

/**
 * Linking the domain (`POST /domain-settings`), shared by the activation
 * banner's "Add your domain" dialog and General's Domain card: the host typed,
 * the request, and the "add anyway" question a domain that did not answer the
 * ownership check (`domain_unverified`) gets, with the reason the backend gave.
 * Every other failure is the shared mutation error toast's; a refused host
 * (`invalid_domain`) also turns the field red until it is edited.
 *
 * @param {Object}   [options]
 * @param {Function} [options.onLinked] after the domain is linked
 */
export const useLinkDomain = ( { onLinked } = {} ) => {
	// A host the server refuses focuses the field.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const toast = useToast();
	const mutation = useLinkDomainMutation();
	const [ domain, setDomain ] = useState( '' );
	const [ unverifiedReason, setUnverifiedReason ] = useState( '' );
	const [ confirming, setConfirming ] = useState( false );
	// The server refused the host itself (`invalid_domain`): the field turns
	// red until it is edited, and the shared error toast says why.
	const [ refused, setRefused ] = useState( false );
	// One function for the hook's life: the Domain card seeds the field in an
	// effect keyed on it, and a new one each render ran that effect again and
	// put the host back into a field the user had just cleared.
	const changeDomain = useCallback( ( value ) => {
		setDomain( value );
		setRefused( false );
	}, [] );

	const link = ( force = false ) =>
		mutation.mutate(
			{ domain: domain.trim(), ...( force ? { force: true } : {} ) },
			{
				onSuccess: ( fresh ) => {
					setConfirming( false );
					// Reported once, as a toast: it describes this one link, and the
					// standing answer is the assignment status. The two causes read
					// differently and the state alone does not say which, so the copy
					// names both.
					if ( hostRecordMissing( fresh ) ) {
						toast.info(
							__(
								'The linked host has no proxy record of its own'
							),
							{
								description: sprintf(
									/* translators: %s: the host that was linked */
									__(
										'%s was not put behind the edge: it either resolves through another record in this zone, or has no address to forward to yet. The DNS page shows what the zone holds.'
									),
									fresh?.site_host ||
										fresh?.domain ||
										domain.trim()
								),
							}
						);
					}
					// The account lacks the DNS write permissions, so nothing the operator
					// can do here changes it: the owner has to grant them.
					if ( hostRecordSkipped( fresh ) ) {
						toast.warning(
							__( 'The linked host was not put behind the edge' ),
							{
								description: sprintf(
									/* translators: %s: the host that was linked */
									__(
										'Your Trafficmind account is not allowed to change DNS records, so no proxy record was written for %s. Ask the account owner to give it the permission to add and edit DNS records, then link the domain again.'
									),
									fresh?.site_host ||
										fresh?.domain ||
										domain.trim()
								),
							}
						);
					}
					onLinked?.();
				},
				onError: ( error ) => {
					const invalid = 'invalid_domain' === error?.code;
					setRefused( invalid );
					if ( invalid ) {
						focusInvalid();
					}
					if ( 'domain_unverified' === error?.code && ! force ) {
						setUnverifiedReason( error?.data?.reason ?? '' );
						setConfirming( true );
						return;
					}
					setConfirming( false );
				},
			}
		);

	return {
		// The element holding the domain field (the card's form, the dialog's
		// field).
		formRef,
		domain,
		setDomain: changeDomain,
		domainInvalid: refused,
		linking: mutation.isPending,
		// The "add anyway" question is open.
		confirming,
		unverifiedReason,
		link: () => link( false ),
		force: () => link( true ),
		cancelForce: () => setConfirming( false ),
	};
};
