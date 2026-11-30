import {
	createContext,
	useCallback,
	useEffect,
	useLayoutEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import PropTypes from 'prop-types';
import { __ } from 'lib/i18n';
import { registerToastHandlers } from 'lib/toastBus';
import { Toast } from './Toast';
import styles from './Toast.module.css';

// Errors linger longest; success/info clear quickly.
const DURATIONS = { success: 4000, info: 4000, warning: 6000, error: 8000 };
const MAX_TOASTS = 4;

// Module-level counter for stable, unique ids (Math.random / Date.now not
// needed for identity — a monotonic counter is enough).
let counter = 0;
const nextId = () => `tm-toast-${ ++counter }`;

export const ToastContext = createContext( null );

/**
 * App-wide toast host. Wired once into `lib/mountApp.js` `wrap()` so every
 * admin page root (plain and Shadow-DOM) gets it with no per-page setup.
 *
 * Renders its stack inline — no portal — so it stays inside the shadow root
 * (inheriting the injected tokens/CSS) exactly like `Dialog`/`Drawer`. The
 * top offset clears the wp-admin bar; the stack is capped at MAX_TOASTS
 * (oldest drops first).
 * @param {Object} props
 * @param {Node}   props.children app content
 */
export const ToastProvider = ( { children } ) => {
	const [ toasts, setToasts ] = useState( [] );
	const [ top, setTop ] = useState( 48 );

	// Keep the stack below the wp-admin bar (32px desktop / 46px mobile).
	useLayoutEffect( () => {
		const measure = () => {
			const bar = document.getElementById( 'wpadminbar' );
			setTop( ( bar?.getBoundingClientRect().height ?? 32 ) + 16 );
		};
		measure();
		window.addEventListener( 'resize', measure );
		return () => window.removeEventListener( 'resize', measure );
	}, [] );

	const dismiss = useCallback( ( id ) => {
		setToasts( ( list ) => list.filter( ( t ) => t.id !== id ) );
	}, [] );

	const show = useCallback( ( type, message, opts = {} ) => {
		const id = nextId();
		const toast = {
			id,
			type,
			message,
			description: opts.description,
			action: opts.action,
			duration: opts.duration ?? DURATIONS[ type ] ?? 5000,
		};
		setToasts( ( list ) => {
			const next = [ ...list, toast ];
			return next.length > MAX_TOASTS
				? next.slice( next.length - MAX_TOASTS )
				: next;
		} );
		return id;
	}, [] );

	const api = useMemo(
		() => ( {
			success: ( message, opts ) => show( 'success', message, opts ),
			error: ( message, opts ) => show( 'error', message, opts ),
			info: ( message, opts ) => show( 'info', message, opts ),
			warning: ( message, opts ) => show( 'warning', message, opts ),
			dismiss,
		} ),
		[ show, dismiss ]
	);

	// Expose this API to non-React callers (queryClient's MutationCache).
	useEffect( () => registerToastHandlers( api ), [ api ] );

	return (
		<ToastContext.Provider value={ api }>
			{ children }
			{ toasts.length > 0 && (
				<div
					className={ styles.tmToastViewport }
					style={ { '--tm-toast-top': `${ top }px` } }
					role="region"
					aria-label={ __( 'Notifications' ) }
				>
					{ toasts.map( ( toast ) => (
						<Toast
							key={ toast.id }
							toast={ toast }
							onDismiss={ dismiss }
						/>
					) ) }
				</div>
			) }
		</ToastContext.Provider>
	);
};

ToastProvider.propTypes = { children: PropTypes.node };
