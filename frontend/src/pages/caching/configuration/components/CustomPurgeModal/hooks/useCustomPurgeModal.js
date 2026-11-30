import { useState, useEffect, useRef } from '@wordpress/element';

const domainName = window.durabl?.siteHost || 'example.com';

export const useCustomPurgeModal = ( { show, onPurge, onHide } ) => {
	const urlRef = useRef( null );
	const hostnameRef = useRef( null );
	const prefixRef = useRef( null );

	const refs = { url: urlRef, hostname: hostnameRef, prefix: prefixRef };

	const [ errors, setErrors ] = useState( {
		url: false,
		hostname: false,
		prefix: false,
	} );
	const [ activeTab, setActiveTab ] = useState( 'url' );
	const [ purgeValues, setPurgeValues ] = useState( {
		url: '',
		hostname: '',
		prefix: '',
	} );

	useEffect( () => {
		if ( ! show ) {
			setActiveTab( 'url' );
			setPurgeValues( { url: '', hostname: '', prefix: '' } );
			setErrors( { url: false, hostname: false, prefix: false } );
		}
	}, [ show ] );

	const handleValueChange = ( tab, value ) => {
		setPurgeValues( ( prev ) => ( { ...prev, [ tab ]: value } ) );
		setErrors( ( prev ) => ( { ...prev, [ tab ]: false } ) );
	};

	const handlePurge = () => {
		const content = purgeValues[ activeTab ]
			.split( '\n' )
			.map( ( s ) => s.trim() )
			.filter( Boolean );

		if ( ! content.length ) {
			refs[ activeTab ].current?.focus();
			setErrors( ( prev ) => ( { ...prev, [ activeTab ]: true } ) );
			return;
		}

		onPurge( 'custom', activeTab, content );
		onHide();
	};

	return {
		domainName,
		refs,
		errors,
		activeTab,
		setActiveTab,
		purgeValues,
		handleValueChange,
		handlePurge,
	};
};
