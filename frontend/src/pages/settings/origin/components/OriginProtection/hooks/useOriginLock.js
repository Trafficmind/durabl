import { useState } from '@wordpress/element';
import { isMultisite } from 'lib/networkScope';
import {
	useOriginLockQuery,
	useUpdateOriginLockMutation,
} from '../../../hooks/useOriginProtectionApi';
import {
	hostsMessage,
	pausedMessage,
	pausedReason,
	refusalMessage,
} from '../originLockMessages';

/**
 * The origin lock switch. Switching off always goes through; switching on can
 * come back refused, and the reason stays on the card until the next click.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.notServedShown] the card already warns that the
 *                                           domain is not served through Trafficmind.
 */
export const useOriginLock = ( { notServedShown = false } = {} ) => {
	const { data, isLoading, isError } = useOriginLockQuery();
	const mutation = useUpdateOriginLockMutation();
	const [ refused, setRefused ] = useState( null );

	const enabled = !! data?.enabled;

	const toggle = () => {
		setRefused( null );
		mutation.mutate( ! enabled, {
			onSuccess: ( response ) => setRefused( response?.refused ?? null ),
		} );
	};

	return {
		enabled,
		unknown: isLoading || isError,
		pending: mutation.isPending,
		refusal: refusalMessage( refused ),
		paused: !! pausedMessage( data ),
		pausedReason: pausedReason( data, notServedShown ),
		plainHttp: !! data?.plain_http,
		hostsText: hostsMessage( data?.hosts, isMultisite() ),
		toggle,
	};
};
