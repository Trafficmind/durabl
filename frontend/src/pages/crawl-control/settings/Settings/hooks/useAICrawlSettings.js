import { useState, useCallback, useMemo } from '@wordpress/element';
import {
	useCrawlSettingsQuery,
	useUpdateCrawlSettingsMutation,
} from '../../hooks/useCrawlSettingsApi';
import { __ } from 'lib/i18n';
import { errorMessage } from 'lib/apiError';
import { cutToBytes } from './cutToBytes';

// Mirror Service\CrawlerBlockResponse::MAX_BYTES and DEFAULT_POLICY (and the panel's
// own limit): the form checks UTF-8 bytes before the server refuses the same value.
const MAX_MESSAGE_LENGTH = 500;
const DEFAULT_MESSAGE =
	'Contact the site owner if you believe access was blocked in error.';

const defaultSettings = {
	response_code: 403,
	response_message: DEFAULT_MESSAGE,
};

// Mirrors the `response_code` enum of PUT /ai-crawlers/settings.
const allowedResponseCodes = [ 402, 403 ];

// The preview's address bar: this site's host where the bootstrap carries it.
const PREVIEW_HOST = window.durabl?.siteHost || 'example.com';

export const useAICrawlSettings = () => {
	const id = null;

	const settingsQuery = useCrawlSettingsQuery( { domainId: id } );
	const saveMutation = useUpdateCrawlSettingsMutation();

	const loadedSettings = useMemo( () => {
		const data = settingsQuery.data?.data;
		if ( ! data ) {
			return defaultSettings;
		}
		const responseCode = Number( data.response_code );
		return {
			response_code: allowedResponseCodes.includes( responseCode )
				? responseCode
				: defaultSettings.response_code,
			response_message: data.response_message || DEFAULT_MESSAGE,
		};
	}, [ settingsQuery.data ] );

	const [ form, setForm ] = useState( defaultSettings );
	const [ formInitialized, setFormInitialized ] = useState( false );

	// Seed from the settings themselves, never from the response envelope: a
	// read that answered without them would latch the defaults in as the zone's
	// saved policy, and the real ones — once they arrive — would then read as
	// unsaved edits.
	if ( ! formInitialized && settingsQuery.data?.data ) {
		setForm( loadedSettings );
		setFormInitialized( true );
	}

	const normalizedMessage = useMemo(
		() => form.response_message.trim(),
		[ form.response_message ]
	);

	const hasChanges = useMemo(
		() =>
			form.response_code !== loadedSettings.response_code ||
			form.response_message !== loadedSettings.response_message,
		[ form, loadedSettings ]
	);

	// One count drives the counter, the field's error and the save guard: the
	// UTF-8 bytes of the trimmed message, which is what the server measures.
	const messageBytes = useMemo(
		() => new Blob( [ normalizedMessage ] ).size,
		[ normalizedMessage ]
	);
	const isMessageTooLong = messageBytes > MAX_MESSAGE_LENGTH;

	const isFormValid =
		allowedResponseCodes.includes( Number( form.response_code ) ) &&
		normalizedMessage.length >= 1 &&
		! isMessageTooLong;

	// A save replaces both fields upstream, so an unread zone is not something
	// to write over: until the settings have landed the draft is this form's own
	// defaults, whatever has been typed into it.
	const isSaveDisabled =
		saveMutation.isPending ||
		! formInitialized ||
		! hasChanges ||
		! isFormValid;

	// An edit or a cancel makes the previous failure stale: the footer swaps
	// Save for Retry while it stands, so leaving it would freeze the button.
	const { reset: resetSave } = saveMutation;
	const hasSaveError = saveMutation.isError;
	const clearSaveError = useCallback( () => {
		if ( hasSaveError ) {
			resetSave();
		}
	}, [ hasSaveError, resetSave ] );

	const handleCodeChange = useCallback(
		( value ) => {
			clearSaveError();
			setForm( ( prev ) => ( {
				...prev,
				response_code: Number( value ),
			} ) );
		},
		[ clearSaveError ]
	);

	const handleMessageChange = useCallback(
		( value ) => {
			clearSaveError();
			setForm( ( prev ) => ( { ...prev, response_message: value } ) );
		},
		[ clearSaveError ]
	);

	// Reset to the same policy text the panel and local firewall use.
	const handleResetMessage = useCallback(
		() => handleMessageChange( DEFAULT_MESSAGE ),
		[ handleMessageChange ]
	);

	const handleCancel = useCallback( () => {
		clearSaveError();
		setForm( loadedSettings );
	}, [ clearSaveError, loadedSettings ] );

	// Retry shares this guard: the button carries no disabled state, so a
	// failed save must not become a way past the draft's own validation.
	const handleSave = () => {
		if ( isSaveDisabled ) {
			return;
		}
		saveMutation.mutate( {
			domainId: id,
			response_code: Number( form.response_code ),
			response_message: normalizedMessage,
		} );
	};

	// TM-2675's footer swaps Save for Retry while a save failure stands, and
	// Retry re-sends that save. Only the save: a failed *read* is reported by the
	// page's PageErrorBanner and blocks the form, so it has nothing to retry here.
	const handleRetry = () => {
		if ( hasSaveError ) {
			handleSave();
		}
	};

	const codeOptions = [
		{ value: 402, label: __( '402 Payment Required' ) },
		{ value: 403, label: __( '403 Forbidden' ) },
	];

	const previewStatus = useMemo( () => {
		switch ( Number( form.response_code ) ) {
			case 402:
				return __( 'Payment Required' );
			default:
				return __( 'Access denied' );
		}
	}, [ form.response_code ] );

	return {
		form,
		codeOptions,
		previewStatus,
		maxLength: MAX_MESSAGE_LENGTH,
		messageBytes,
		// Marks the field and the counter whenever the message is over the
		// limit, an unedited one too: the panel accepts 500 characters, which
		// can be more than 500 bytes.
		isMessageTooLong,
		isSaving: saveMutation.isPending,
		// The save failure alone: the read's own failure belongs to the page
		// banner, and printing it here as well reported one outage twice.
		error: hasSaveError ? errorMessage( saveMutation.error ) : null,
		hasChanges,
		isSaveDisabled,
		handleCodeChange,
		handleMessageChange,
		handleResetMessage,
		canResetMessage:
			DEFAULT_MESSAGE !== form.response_message &&
			! saveMutation.isPending,
		defaultMessage: DEFAULT_MESSAGE,
		previewHost: PREVIEW_HOST,
		// The page shows the message as it would be saved: trimmed, and over the
		// limit only what fits (the field and the counter mark the rest).
		previewMessage:
			cutToBytes( normalizedMessage, MAX_MESSAGE_LENGTH ) ||
			DEFAULT_MESSAGE,
		handleCancel,
		handleRetry,
		handleSave,
	};
};
