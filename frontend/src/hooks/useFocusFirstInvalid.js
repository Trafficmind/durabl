import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
// Relative, not `lib/…`: a test of a business hook maps this file with
// `jest.requireActual`, and the jest preset resolves no webpack alias.
import { focusFirstInvalid } from '../lib/focusFirstInvalid';

/**
 * Focus on a form's first invalid field after a refused submit
 * (`lib/focusFirstInvalid`). The business hook holds it: `ref` goes on the
 * form (or the element holding its fields), and `focusInvalid()` is called
 * where a submit sets a field error — the hook's own check on Save or Enter,
 * or a server refusal that names the field — never where a field is checked
 * while it is edited. The focus moves once that render is committed, so the
 * field is marked invalid by then.
 *
 * @return {{ref: Object, focusInvalid: Function}} the form's ref and the request
 */
export const useFocusFirstInvalid = () => {
	const ref = useRef( null );
	const [ request, setRequest ] = useState( 0 );

	useEffect( () => {
		if ( ! request || focusFirstInvalid( ref.current ) ) {
			return;
		}
		// A field disabled while its save ran (Link domain, the license key)
		// may be enabled a render after the refusal: one more try then.
		const frame = window.requestAnimationFrame( () =>
			focusFirstInvalid( ref.current )
		);
		return () => window.cancelAnimationFrame( frame );
	}, [ request ] );

	const focusInvalid = useCallback(
		() => setRequest( ( count ) => count + 1 ),
		[]
	);

	return { ref, focusInvalid };
};
