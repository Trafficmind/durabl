import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Note } from 'components/Note';
import { Select } from 'components/Select';
import { TruncatedLabel } from 'components/TruncatedLabel';

import { useSignInOverview } from './hooks/useSignInOverview';
import { SIGN_IN_OVERVIEW_ANCHOR } from './anchor';
import styles from './styles.module.css';

// Looked up, never chosen by a ternary between two `__()` (frontend CLAUDE.md).
const EMPTY_TEXT = {
	loading: __( 'Loading…' ),
	empty: __( 'No user roles' ),
};

const HEADER_ID = {
	twoFactorPolicy: 'tm-ls-overview-h-2fa-policy',
	passkeyPolicy: 'tm-ls-overview-h-passkey-policy',
};

// A select is named by its column and its role, so the two in one row do not
// read alike. It fills its column, so a column's selects are all one width.
const PolicySelect = ( { cell, headerId, roleId } ) =>
	cell ? (
		<span role="cell">
			<Select
				className={ styles.policy }
				compact
				options={ cell.options }
				value={ cell.value }
				disabled={ cell.disabled }
				ariaLabelledBy={ `${ headerId } ${ roleId }` }
				onChange={ cell.onChange }
			/>
		</span>
	) : (
		<span role="cell" />
	);

// The count carries its method's name for the stacked phone layout, where the
// header row is gone. Figma right-aligns the 2FA count and left-aligns the
// passkey count; `start` is the latter.
const Count = ( { label, start = false, children } ) => (
	<span role="cell" className={ start ? undefined : styles.number }>
		<span className={ styles.cellLabel } aria-hidden="true">
			{ label }
		</span>
		{ children }
	</span>
);

/**
 * Login Security → Settings → Sign-in overview (Figma): per role, how many users
 * have 2FA and passkeys and each method's policy for the role. It replaces the
 * per-method policy tables.
 */
export const SignInOverview = () => {
	const { landingRef, landed, isLoading, rows, hasRequiredPasskeyRole } =
		useSignInOverview();

	return (
		<section
			id={ SIGN_IN_OVERVIEW_ANCHOR }
			ref={ landingRef }
			className={ classNames(
				styles.card,
				styles.landingTarget,
				landed && styles.landed
			) }
		>
			<h2 className={ styles.title }>{ __( 'Sign-in overview' ) }</h2>
			<div
				className={ styles.table }
				role="table"
				aria-label={ __( 'Sign-in policy by role' ) }
			>
				<div className={ styles.header } role="row">
					<span role="columnheader">{ __( 'Role' ) }</span>
					<span role="columnheader" className={ styles.number }>
						{ __( '2FA' ) }
					</span>
					<span id={ HEADER_ID.twoFactorPolicy } role="columnheader">
						{ __( '2FA policy' ) }
					</span>
					<span role="columnheader">{ __( 'Passkeys' ) }</span>
					<span id={ HEADER_ID.passkeyPolicy } role="columnheader">
						{ __( 'Passkey policy' ) }
					</span>
				</div>
				{ rows.map( ( row ) => {
					const roleId = `tm-ls-overview-${ row.role }`;

					return (
						<div
							key={ row.role }
							className={ styles.row }
							role="row"
						>
							<TruncatedLabel
								bare
								className={ styles.role }
								id={ roleId }
								role="rowheader"
								text={ row.title }
							/>
							<Count label={ __( '2FA' ) }>
								{ row.twoFactor?.count }
							</Count>
							<PolicySelect
								cell={ row.twoFactor }
								headerId={ HEADER_ID.twoFactorPolicy }
								roleId={ roleId }
							/>
							<Count label={ __( 'Passkeys' ) } start>
								{ row.passkeys?.count }
							</Count>
							<PolicySelect
								cell={ row.passkeys }
								headerId={ HEADER_ID.passkeyPolicy }
								roleId={ roleId }
							/>
						</div>
					);
				} ) }
			</div>
			{ /* One box for loading and for empty, so nothing jumps when the
			     draft lands; outside the table, which holds rows only. */ }
			{ 0 === rows.length && (
				<span className={ styles.empty }>
					{ EMPTY_TEXT[ isLoading ? 'loading' : 'empty' ] }
				</span>
			) }
			{ hasRequiredPasskeyRole && (
				<Note className={ styles.note }>
					{ __(
						'Required passkeys are shown to users and on the Users screen, but are not enforced at sign-in because a passkey can only be added after signing in'
					) }
				</Note>
			) }
		</section>
	);
};
