import { useEffect, useRef, useState } from '@wordpress/element';
import classNames from 'classnames';
import PropTypes from 'prop-types';
import {
	CircleCheckIcon,
	CircleXIcon,
	CircleInfoIcon,
	TriangleAlertIcon,
	XIcon,
} from 'assets/icons';
import { __ } from 'lib/i18n';
import styles from './Toast.module.css';

const ICONS = {
	success: CircleCheckIcon,
	error: CircleXIcon,
	info: CircleInfoIcon,
	warning: TriangleAlertIcon,
};

const VARIANTS = {
	success: styles.tmToastSuccess,
	error: styles.tmToastError,
	info: styles.tmToastInfo,
	warning: styles.tmToastWarning,
};

/**
 * A single toast row. Owns its own auto-dismiss timer, which pauses on hover
 * and resumes (with the remaining time) on leave. Errors/warnings announce
 * assertively; success/info politely.
 * @param {Object}   props
 * @param {Object}   props.toast     the toast descriptor from the provider
 * @param {Function} props.onDismiss called with the toast id to remove it
 */
export const Toast = ( { toast, onDismiss } ) => {
	const { id, type, message, description, action, duration } = toast;
	const Icon = ICONS[ type ] ?? CircleInfoIcon;
	const assertive = type === 'error' || type === 'warning';

	const remainingRef = useRef( duration );
	const startedRef = useRef( 0 );
	const [ paused, setPaused ] = useState( false );

	useEffect( () => {
		if ( paused || ! duration ) {
			return;
		}
		startedRef.current = Date.now();
		const timer = setTimeout( () => onDismiss( id ), remainingRef.current );
		return () => {
			clearTimeout( timer );
			// Bank the elapsed slice so the next run finishes the countdown.
			remainingRef.current -= Date.now() - startedRef.current;
		};
	}, [ paused, duration, id, onDismiss ] );

	return (
		<div
			className={ classNames( styles.tmToast, VARIANTS[ type ] ) }
			role={ assertive ? 'alert' : 'status' }
			aria-live={ assertive ? 'assertive' : 'polite' }
			onMouseEnter={ () => setPaused( true ) }
			onMouseLeave={ () => setPaused( false ) }
		>
			<span className={ styles.tmToastIcon }>
				<Icon size={ 18 } />
			</span>
			<div className={ styles.tmToastBody }>
				<p className={ styles.tmToastMessage }>{ message }</p>
				{ description && (
					<p className={ styles.tmToastDescription }>
						{ description }
					</p>
				) }
				{ action && (
					<button
						type="button"
						className={ styles.tmToastAction }
						onClick={ () => {
							action.onClick?.();
							onDismiss( id );
						} }
					>
						{ action.label }
					</button>
				) }
			</div>
			<button
				type="button"
				className={ styles.tmToastClose }
				aria-label={ __( 'Dismiss notification' ) }
				onClick={ () => onDismiss( id ) }
			>
				<XIcon size={ 16 } />
			</button>
		</div>
	);
};

Toast.propTypes = {
	toast: PropTypes.shape( {
		id: PropTypes.string.isRequired,
		type: PropTypes.oneOf( [ 'success', 'error', 'info', 'warning' ] )
			.isRequired,
		message: PropTypes.node.isRequired,
		description: PropTypes.node,
		action: PropTypes.shape( {
			label: PropTypes.node.isRequired,
			onClick: PropTypes.func,
		} ),
		duration: PropTypes.number,
	} ).isRequired,
	onDismiss: PropTypes.func.isRequired,
};
