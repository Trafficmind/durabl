import { Component } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { reportError } from 'lib/errorLogger';
import { Button } from 'components/Button';
import styles from './styles.module.css';

/**
 * Catches synchronous render errors in its subtree so a crash shows a graceful
 * fallback instead of blanking the (shadow-root) page, and reports the error.
 *
 * `fallback` replaces the default full-viewport card. Pass `null` for a small
 * global surface whose failure should be silent — the default card is sized to
 * fill the page, which is wrong in a banner-sized slot. The error is reported
 * either way.
 */
export class ErrorBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { hasError: false };
		this.handleReload = this.handleReload.bind( this );
	}

	static getDerivedStateFromError() {
		return { hasError: true };
	}

	componentDidCatch( error, info ) {
		reportError( error, {
			source: 'boundary',
			page: this.props.page ?? null,
			componentStack: info?.componentStack ?? null,
		} );
	}

	handleReload() {
		window.location.reload();
	}

	// Fill exactly from the fallback's top down to where the footer starts, so
	// the page fills the viewport with no scroll — regardless of the admin bar,
	// update notices, or footer height (which pure CSS can't account for).
	sizeWrap( node ) {
		if ( ! node ) {
			return;
		}
		// Fill from the fallback's top down to the viewport bottom...
		const top = node.getBoundingClientRect().top;
		node.style.minHeight = `${ Math.max( 0, window.innerHeight - top ) }px`;
		// ...then trim by whatever still overflows below it — our footer, the
		// WordPress admin footer (#wpfooter), any notices — so the page never
		// scrolls, without hardcoding those heights.
		const overflow =
			document.documentElement.scrollHeight - window.innerHeight;
		if ( overflow > 0 ) {
			node.style.minHeight = `${ Math.max(
				0,
				node.offsetHeight - overflow
			) }px`;
		}
	}

	render() {
		if ( ! this.state.hasError ) {
			return this.props.children;
		}

		// `null` is a deliberate choice, so only an absent prop takes the default.
		if ( undefined !== this.props.fallback ) {
			return this.props.fallback;
		}

		return (
			<div className={ styles.wrap } ref={ this.sizeWrap }>
				<div className={ styles.card }>
					<h2 className={ styles.title }>
						{ __( 'The Durabl page could not be displayed' ) }
					</h2>
					<p className={ styles.message }>
						{ __(
							'This page could not load correctly. Reloading usually fixes it.'
						) }
					</p>
					<Button onClick={ this.handleReload }>
						{ __( 'Reload page' ) }
					</Button>
				</div>
			</div>
		);
	}
}
