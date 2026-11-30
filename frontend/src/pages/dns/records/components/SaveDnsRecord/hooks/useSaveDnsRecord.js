import { useState, useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import {
	useAddDnsRecordMutation,
	useEditDnsRecordMutation,
} from '../../../hooks/useDnsRecordsApi';
import {
	DNS_RECORD_TYPES,
	FIELDS_BY_DNS_RECORD_TYPE,
	MAIN_DNS_RECORD_FIELDS,
	NUMERIC_FIELD_KEYS,
	NUMERIC_FIELD_CONFIG_BY_NAME,
	STRING_FIELD_CONFIG_BY_NAME,
} from '../../../constants';

// ── Content helpers ────────────────────────────────────────────────────────────

const joinContentStrings = ( ...strings ) =>
	strings
		.filter( ( s ) => s !== '' && s !== null && s !== undefined )
		.join( ' ' );

const formatLocSeconds = ( v ) => {
	const n = parseFloat( v );
	return isNaN( n ) ? '0.000' : n.toFixed( 3 );
};

const formatLocMeters = ( v ) => {
	const n = parseFloat( v );
	return isNaN( n ) ? '0.00m' : n.toFixed( 2 ) + 'm';
};

const addQuotes = ( str, withCheck = false ) => {
	if ( str === null || str === undefined || str === '' ) {
		return '';
	}
	if ( withCheck ) {
		if ( /^['"].*['"]$/.test( str ) ) {
			return str;
		}
	}
	return `"${ str }"`;
};

const ensureDot = ( domain ) => {
	if ( ! domain ) {
		return domain;
	}
	return domain.endsWith( '.' ) ? domain : domain + '.';
};

export const ensureDomainName = ( name, domainName ) => {
	if ( ! name ) {
		return domainName;
	}
	if ( name.endsWith( '.' ) ) {
		name = name.slice( 0, -1 );
	}
	if ( name === '@' ) {
		return domainName;
	}
	const suffix = `.${ domainName }`;
	return name === domainName || name.endsWith( suffix )
		? name
		: `${ name }${ suffix }`;
};

const toNumber = ( value ) => {
	if ( value === '' || value === null || value === undefined ) {
		return undefined;
	}
	const n = Number( value );
	return isNaN( n ) ? undefined : n;
};

export const getContent = ( type, formData ) => {
	switch ( type ) {
		case DNS_RECORD_TYPES.CAA:
			return joinContentStrings(
				formData.flags,
				formData.tag,
				addQuotes( formData.value )
			);
		case DNS_RECORD_TYPES.CERT:
			return joinContentStrings(
				formData.cert_type,
				formData.key_tag,
				formData.algorithm,
				formData.certificate
			);
		case DNS_RECORD_TYPES.DNSKEY:
			return joinContentStrings(
				formData.flags,
				formData.protocol,
				formData.algorithm,
				formData.public_key
			);
		case DNS_RECORD_TYPES.DS:
			return joinContentStrings(
				formData.key_tag,
				formData.algorithm,
				formData.digest_type,
				formData.digest
			);
		case DNS_RECORD_TYPES.HTTPS:
			return joinContentStrings(
				formData.priority,
				ensureDot( formData.target ),
				formData.value
			);
		case DNS_RECORD_TYPES.LOC:
			return joinContentStrings(
				formData.lat_degrees,
				formData.lat_minutes,
				formatLocSeconds( formData.lat_seconds ),
				formData.lat_direction,
				formData.long_degrees,
				formData.long_minutes,
				formatLocSeconds( formData.long_seconds ),
				formData.long_direction,
				formatLocMeters( formData.altitude ),
				formatLocMeters( formData.size ),
				formatLocMeters( formData.precision_horz ),
				formatLocMeters( formData.precision_vert )
			);
		case DNS_RECORD_TYPES.MX:
			return joinContentStrings(
				formData.priority,
				ensureDot( formData.target )
			);
		case DNS_RECORD_TYPES.NAPTR:
			return joinContentStrings(
				formData.order,
				formData.preference,
				addQuotes( formData.flags ),
				addQuotes( formData.service ),
				addQuotes( formData.regex ),
				formData.replacement
			);
		case DNS_RECORD_TYPES.SMIMEA:
			return joinContentStrings(
				formData.usage,
				formData.selector,
				formData.matching_type,
				formData.certificate
			);
		case DNS_RECORD_TYPES.SRV:
			return joinContentStrings(
				formData.priority,
				formData.weight,
				formData.port,
				ensureDot( formData.target )
			);
		case DNS_RECORD_TYPES.SSHFP:
			return joinContentStrings(
				formData.algorithm,
				formData.fingerprint_type,
				formData.fingerprint
			);
		case DNS_RECORD_TYPES.SVCB:
			return joinContentStrings(
				formData.priority,
				ensureDot( formData.target ),
				formData.value
			);
		case DNS_RECORD_TYPES.TLSA:
			return joinContentStrings(
				formData.usage,
				formData.selector,
				formData.matching_type,
				formData.certificate
			);
		case DNS_RECORD_TYPES.TXT:
			return addQuotes( formData.content, true );
		case DNS_RECORD_TYPES.URI:
			return joinContentStrings(
				formData.priority,
				formData.weight,
				addQuotes( formData.target )
			);
		default:
			return formData.content;
	}
};

// ── Validation ────────────────────────────────────────────────────────────────

const validateForm = ( form, type ) => {
	const errors = {};
	const currentFields = FIELDS_BY_DNS_RECORD_TYPE[ type ] || [];

	// record_name always required
	if ( ! form.record_name?.trim() ) {
		errors.record_name = __( 'Enter a name for the DNS record' );
	}

	// content (non-TXT types)
	if (
		currentFields.includes( 'content' ) &&
		type !== DNS_RECORD_TYPES.TXT
	) {
		if ( ! form.content?.trim() ) {
			errors.content = __(
				'Enter the required content for this DNS record'
			);
		}
	}

	// TXT content with quote validation
	if (
		type === DNS_RECORD_TYPES.TXT &&
		currentFields.includes( 'content' )
	) {
		const v = form.content?.trim() || '';
		if ( ! v ) {
			errors.content = __(
				'Enter the required content for this DNS record'
			);
		} else {
			const hasQuotes = v.startsWith( '"' ) && v.endsWith( '"' );
			const noQuotes = ! v.includes( '"' );
			if ( ! hasQuotes && ! noQuotes ) {
				errors.content = __(
					'Record content is not quoted correctly; ensure it begins and ends with double quote (") characters'
				);
			}
		}
	}

	// String fields
	Object.entries( STRING_FIELD_CONFIG_BY_NAME ).forEach(
		( [ fieldName, config ] ) => {
			if (
				currentFields.includes( fieldName ) &&
				config.validation?.required
			) {
				if ( ! form[ fieldName ]?.trim() ) {
					errors[ fieldName ] = sprintf(
						/* translators: %s: the name of a DNS record field, e.g. "Target". */
						__( '%s is required' ),
						config.label
					);
				}
			}
		}
	);

	// Numeric fields
	Object.entries( NUMERIC_FIELD_CONFIG_BY_NAME ).forEach(
		( [ fieldName, config ] ) => {
			if ( ! currentFields.includes( fieldName ) ) {
				return;
			}
			const val = form[ fieldName ];
			const n = Number( val );
			if (
				config.validation?.required &&
				( val === '' || val === undefined || val === null )
			) {
				errors[ fieldName ] = sprintf(
					/* translators: %s: the name of a DNS record field, e.g. "Port". */
					__( '%s is required' ),
					config.label
				);
			} else if ( val !== '' && val !== undefined && val !== null ) {
				if ( config.validation?.integer && ! Number.isInteger( n ) ) {
					errors[ fieldName ] = __( 'Value must be an integer' );
				} else if (
					config.validation?.min &&
					n < config.validation.min.value
				) {
					errors[ fieldName ] = config.validation.min.message;
				} else if (
					config.validation?.max &&
					n > config.validation.max.value
				) {
					errors[ fieldName ] = config.validation.max.message;
				}
			}
		}
	);

	// NAPTR flags
	if (
		type === DNS_RECORD_TYPES.NAPTR &&
		currentFields.includes( 'flags' )
	) {
		const flags = form.flags || '';
		if ( ! flags ) {
			errors.flags = __( 'Enter the required flags for this DNS record' );
		} else if (
			flags.length !== 1 ||
			! [ 'S', 'A', 'U', 'P' ].includes( flags )
		) {
			errors.flags = __( 'Enter one value: S, A, U or P' );
		}
	}

	// DNSKEY flags
	if (
		type === DNS_RECORD_TYPES.DNSKEY &&
		currentFields.includes( 'flags' )
	) {
		const n = Number( form.flags );
		if ( form.flags === '' || form.flags === undefined ) {
			errors.flags = __( 'Enter the required flags for this DNS record' );
		} else if ( n < 0 || n > 65535 ) {
			errors.flags = __( 'Value must be between 0 and 65535' );
		}
	}

	return Object.keys( errors ).length === 0 ? null : errors;
};

// ── Hook ──────────────────────────────────────────────────────────────────────

// `0` is the `TTL_SELECT_OPTIONS.AUTO` value — used as the default so the
// select renders "Auto" out of the box and the value the user sees matches
// what `getTTLLabel` resolves in the list. Any other default (e.g. `1`)
// would land outside the option set, leak through to the server as a raw
// number, and surface as `'1'` in the table because `getTTLLabel` would
// not find a matching option.
const DEFAULT_TTL = 0;

const getInitialForm = ( dnsRecord ) => {
	if ( ! dnsRecord ) {
		return {
			type: DNS_RECORD_TYPES.A,
			record_name: '',
			content: '',
			ttl: DEFAULT_TTL,
			proxy_status: false,
			comment: '',
		};
	}
	return {
		type: dnsRecord.type || DNS_RECORD_TYPES.A,
		record_name: dnsRecord.name || '',
		content: dnsRecord.content || '',
		ttl: dnsRecord.ttl ?? DEFAULT_TTL,
		proxy_status: dnsRecord.proxy_status ?? false,
		comment: dnsRecord.comment || '',
		...( dnsRecord.details || {} ),
	};
};

export const useSaveDnsRecord = ( {
	domainName,
	dnsRecord,
	onClose,
	isAddRecord,
} ) => {
	// A refused Save focuses the first field it marked.
	const { ref: formRef, focusInvalid } = useFocusFirstInvalid();
	const [ form, setForm ] = useState( () => getInitialForm( dnsRecord ) );
	const [ errors, setErrors ] = useState( {} );
	const [ isSubmitDisabled, setIsSubmitDisabled ] = useState( false );
	const [ type, setType ] = useState( dnsRecord?.type || DNS_RECORD_TYPES.A );
	const [ proxyStatus, setProxyStatus ] = useState(
		dnsRecord?.proxy_status ?? false
	);
	const previousTtlRef = useRef( null );

	const addMutation = useAddDnsRecordMutation();
	const editMutation = useEditDnsRecordMutation();

	const currentFields = FIELDS_BY_DNS_RECORD_TYPE[ type ] || [];

	useEffect( () => {
		if ( dnsRecord ) {
			setForm( getInitialForm( dnsRecord ) );
			setType( dnsRecord.type || DNS_RECORD_TYPES.A );
			setProxyStatus( dnsRecord.proxy_status ?? false );
		}
	}, [ dnsRecord ] );

	const updateField = ( field, value ) => {
		setForm( ( prev ) => ( { ...prev, [ field ]: value } ) );
		if ( errors[ field ] ) {
			setErrors( ( prev ) => {
				const next = { ...prev };
				delete next[ field ];
				return next;
			} );
		}
	};

	const handleTypeChange = ( newType ) => {
		const prevName = form.record_name;
		const prevComment = form.comment;
		const newForm = {
			type: newType,
			record_name: prevName,
			content: '',
			ttl: form.ttl,
			proxy_status: false,
			comment: prevComment,
		};
		if ( newType === DNS_RECORD_TYPES.CAA ) {
			newForm.flags = 0;
		}
		setForm( newForm );
		setType( newType );
		setProxyStatus( false );
		setErrors( {} );
	};

	const handleProxyStatusChange = ( _field, value ) => {
		setProxyStatus( value );
		if ( value ) {
			previousTtlRef.current = form.ttl;
			updateField( 'ttl', 0 );
		} else {
			updateField( 'ttl', previousTtlRef.current ?? DEFAULT_TTL );
			previousTtlRef.current = null;
		}
		updateField( 'proxy_status', value );
	};

	const buildPayload = () => {
		const normalizedForm = { ...form };
		NUMERIC_FIELD_KEYS.forEach( ( k ) => {
			if ( k in normalizedForm ) {
				normalizedForm[ k ] = toNumber( normalizedForm[ k ] );
			}
		} );

		const recordName = ensureDomainName(
			normalizedForm.record_name,
			domainName
		);
		const details = {};
		Object.entries( normalizedForm ).forEach( ( [ key, value ] ) => {
			if ( ! MAIN_DNS_RECORD_FIELDS.includes( key ) && key !== 'type' ) {
				details[ key ] = value;
			}
		} );

		const ttl = Number( normalizedForm.ttl );

		return {
			name: recordName,
			type,
			content: getContent( type, normalizedForm ),
			ttl: isNaN( ttl ) ? DEFAULT_TTL : ttl,
			proxy_status: proxyStatus,
			comment: normalizedForm.comment || '',
			details,
		};
	};

	const handleSubmit = ( e ) => {
		e.preventDefault();
		const validationErrors = validateForm( form, type );
		if ( validationErrors ) {
			setErrors( validationErrors );
			focusInvalid();
			return;
		}

		setIsSubmitDisabled( true );
		const payload = buildPayload();

		if ( isAddRecord ) {
			addMutation.mutate( payload, {
				onSuccess: () => onClose(),
				onSettled: () => setIsSubmitDisabled( false ),
			} );
		} else {
			editMutation.mutate(
				{ ...payload, id: dnsRecord.id },
				{
					onSuccess: () => onClose(),
					onSettled: () => setIsSubmitDisabled( false ),
				}
			);
		}
	};

	return {
		formRef,
		form,
		errors,
		type,
		proxyStatus,
		isSubmitDisabled,
		currentFields,
		updateField,
		handleTypeChange,
		handleProxyStatusChange,
		handleSubmit,
	};
};
