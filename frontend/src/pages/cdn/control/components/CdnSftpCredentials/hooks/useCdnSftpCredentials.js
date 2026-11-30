import { useEffect, useRef, useState } from '@wordpress/element';
import { getCdnSftpPassword } from '@api';
import { useToast } from 'components/Toast';
import { vettedErrorMessage } from 'lib/apiError';
import { __ } from 'lib/i18n';
import {
	useCdnStorageQuery,
	useGenerateCdnCredentialsMutation,
	useRefreshCdnCredentialsMutation,
} from '../../../hooks/useCdnControlApi';

// Business logic for the SFTP Access Credentials block. Credentials come from
// this site's storage descriptor (`cdn_user`); Generate/Refresh regenerate them
// through the adapter. Copying the server and the username is the shared
// CopyButton's own; the password has no copy control (Figma), only its eye.
//
// The descriptor says only whether a password exists (`has_password`): the
// password itself is fetched when the operator shows it, and kept in this
// component's state alone, never in the polled query cache.
export const useCdnSftpCredentials = () => {
	const toast = useToast();
	const storageQuery = useCdnStorageQuery();
	const credentials = storageQuery.data?.data?.cdn_user ?? null;
	// The read answers `null` until CDN delivery provisions a storage.
	const noStorage = storageQuery.data?.data === null;

	const generate = useGenerateCdnCredentialsMutation();
	const refresh = useRefreshCdnCredentialsMutation();

	const [ showPassword, setShowPassword ] = useState( false );
	const [ password, setPassword ] = useState( '' );

	// The preview's placeholder descriptor carries its masked password inline.
	const inlinePassword = credentials?.password || '';
	const hasPassword = Boolean( credentials?.has_password || inlinePassword );
	const username = credentials?.username || '';

	// New credentials make a fetched password stale: forget it and hide the field.
	// The ref lets a request still in flight tell it was made for older ones.
	const currentUsername = useRef( username );
	useEffect( () => {
		currentUsername.current = username;
		setPassword( '' );
		setShowPassword( false );
	}, [ username ] );

	// A password already held is shown again without a second request.
	const loadPassword = () => {
		if ( inlinePassword || password ) {
			return Promise.resolve( inlinePassword || password );
		}
		const requestedFor = username;
		// A plain request, outside the MutationCache that toasts a failed write:
		// a failed fetch is reported here.
		return getCdnSftpPassword().then(
			( data ) => {
				if ( currentUsername.current !== requestedFor ) {
					return Promise.reject( new Error( 'Credentials changed' ) );
				}
				const value = data?.password || '';
				setPassword( value );
				return value;
			},
			( error ) => {
				toast.error( __( 'Could not load the SFTP password' ), {
					description: vettedErrorMessage( error ),
				} );
				return Promise.reject( error );
			}
		);
	};

	const togglePassword = () => {
		if ( showPassword ) {
			setShowPassword( false );
			return;
		}
		loadPassword().then(
			( value ) => setShowPassword( Boolean( value ) ),
			() => {
				// loadPassword() reported a failed fetch; the field stays masked.
			}
		);
	};

	const sftpHost = credentials?.sftp_host || '';
	const sftpPort = credentials?.sftp_port || 22;

	const serverInfo = credentials
		? `${ sftpHost || 'host' }:${ sftpPort }`
		: '';
	const connectionExample = credentials
		? `sftp -P ${ sftpPort } ${ credentials.username }@${
				sftpHost || 'host'
		  }`
		: '';

	const handleGenerate = () => generate.mutate();
	const handleRefresh = () => {
		if ( credentials?.username ) {
			refresh.mutate( { username: credentials.username } );
		}
	};

	return {
		loading: storageQuery.isLoading,
		isError: storageQuery.isError,
		noStorage,
		credentials,
		hasPassword,
		password: inlinePassword || password,
		serverInfo,
		connectionExample,
		showPassword,
		togglePassword,
		handleGenerate,
		handleRefresh,
		busy: generate.isPending || refresh.isPending,
	};
};
