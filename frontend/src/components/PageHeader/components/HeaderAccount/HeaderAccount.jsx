import classNames from 'classnames';
import { __ } from 'lib/i18n';
import cloudLogo from 'assets/brand/TrafficmindCloud.svg';
import {
	HeaderAccountStates,
	useHeaderAccount,
} from './hooks/useHeaderAccount';
import { useStartsLine } from './hooks/useStartsLine';
import { TruncatedLabel } from '../../../TruncatedLabel';
import styles from '../../styles.module.css';

const ACCOUNT_VALUE = {
	[ HeaderAccountStates.CONNECTED ]: __( 'Connected' ),
	[ HeaderAccountStates.RECONNECT ]: __( 'Reconnect' ),
	[ HeaderAccountStates.DISCONNECT ]: __( 'Disconnect' ),
	[ HeaderAccountStates.COPY ]: __( 'Copy' ),
	[ HeaderAccountStates.DISCONNECTED ]: __( 'Disconnected' ),
};

/**
 * The Trafficmind account state, linking to Settings — or, given `onConnect`
 * (Settings itself), a button that hands the click to the page: connect while
 * disconnected or in need of a reconnect, disconnect while healthy or in a
 * domain conflict, Site Health on a copy of the connected site.
 *
 * Drawn in `.headerAccountGroup`, which `PageHeader`'s layout places and
 * looks for: a header without it (no account state) lays its controls out as
 * it did before the account kept the top right corner.
 *
 * @param {Object}   props
 * @param {Function} [props.onConnect] opens the page's account dialog
 * @param {boolean}  [props.divided]   rule it off from header controls before it.
 *                                     The rule is hidden while the block is on a
 *                                     line of its own, above the controls (kept in
 *                                     the layout, so hiding it cannot pull the
 *                                     block back down)
 */
export const HeaderAccount = ( { onConnect, divided = false } ) => {
	const { state, email, accountUrl } = useHeaderAccount();
	const [ groupRef, startsLine ] = useStartsLine(
		divided && Boolean( state )
	);

	if ( ! state ) {
		return null;
	}

	const content = (
		<>
			<span className={ styles.headerAccountLogo }>
				<img src={ cloudLogo } alt="" />
				<span
					className={ styles.headerAccountDot }
					data-state={ state }
				/>
			</span>
			<span className={ styles.headerAccountText }>
				<span className={ styles.headerAccountLabel }>
					{ __( 'Trafficmind Account' ) }
				</span>
				<TruncatedLabel
					bare
					className={ styles.headerAccountValue }
					text={ email || ACCOUNT_VALUE[ state ] }
				/>
			</span>
		</>
	);

	const withDivider = ( block ) => (
		<span ref={ groupRef } className={ styles.headerAccountGroup }>
			{ divided && (
				<span
					className={ classNames(
						styles.headerAccountDivider,
						startsLine && styles.headerAccountDividerHidden
					) }
					aria-hidden="true"
				/>
			) }
			{ block }
		</span>
	);

	if ( onConnect ) {
		return withDivider(
			<button
				type="button"
				className={ classNames(
					styles.headerAccount,
					styles.headerAccountButton
				) }
				aria-haspopup="dialog"
				onClick={ onConnect }
			>
				{ content }
			</button>
		);
	}

	return withDivider(
		<a href={ accountUrl } className={ styles.headerAccount }>
			{ content }
		</a>
	);
};
