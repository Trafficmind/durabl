import { useMemo, useState } from '@wordpress/element';
import { sprintf } from 'lib/i18n';
import { useCopyText } from 'hooks/useCopyText';
import { LEVELS, crackTime, passwordStrength } from '../passwordStrength';
import {
	DEFAULT_OPTIONS,
	LENGTH_LIMITS,
	generatePassword,
} from '../passwordGenerator';
import { LEVEL_LABEL, TIME_TEXT } from '../strengthText';

/**
 * Business hook for the Password Generator panel: a password — generated, or
 * typed to have its strength checked — the options a new one is generated
 * with, and the meter. A changed option generates a new password at once.
 * Nothing is sent anywhere.
 */
export const usePasswordGeneratorPanel = () => {
	const [ options, setOptions ] = useState( DEFAULT_OPTIONS );
	const [ password, setPassword ] = useState( () =>
		generatePassword( DEFAULT_OPTIONS )
	);
	const { copied, handleCopy } = useCopyText( password );

	const { length, level, seconds } = useMemo(
		() => passwordStrength( password ),
		[ password ]
	);

	const change = ( patch ) => {
		const next = { ...options, ...patch };
		setOptions( next );
		setPassword( generatePassword( next ) );
	};

	const time = seconds === null ? null : crackTime( seconds );

	return {
		password,
		setPassword,
		length,
		level,
		// How many of the meter's segments the level fills, one per level.
		filled: level
			? LEVELS.findIndex( ( { key } ) => key === level ) + 1
			: 0,
		segments: LEVELS.length,
		strengthText:
			level && time
				? sprintf(
						'%1$s · %2$s',
						LEVEL_LABEL[ level ],
						TIME_TEXT[ time.unit ]( time.count )
				  )
				: '',
		options,
		lengthLimits: LENGTH_LIMITS,
		setLength: ( value ) => change( { length: Number( value ) } ),
		toggle: ( key ) => change( { [ key ]: ! options[ key ] } ),
		generate: () => setPassword( generatePassword( options ) ),
		copied,
		handleCopy,
	};
};
