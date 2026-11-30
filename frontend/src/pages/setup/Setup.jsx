import { createInterpolateElement } from '@wordpress/element';
import durablMark from 'assets/brand/DurablMark.svg';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { Dialog } from 'components/Dialog';
import { PRIVACY_URL, TERMS_URL } from 'lib/durablSite';
import { __ } from 'lib/i18n';
import { useSetup } from './hooks/useSetup';
import styles from './styles.module.css';

const keepOpen = () => {};

export const Setup = () => {
	const { action, nonce, cancelAction, cancelNonce, adminPostUrl } =
		window.durablSetup;
	const {
		termsAccepted,
		privacyAccepted,
		ready,
		handleTermsChange,
		handlePrivacyChange,
	} = useSetup();

	return (
		<Dialog
			open
			onClose={ keepOpen }
			width="513px"
			className={ styles.card }
			label={ __( 'Welcome to Durabl' ) }
		>
			<header className={ styles.header }>
				<span className={ styles.logo }>
					<img src={ durablMark } alt="" />
				</span>
				<h1 className={ styles.title }>
					{ __( 'Welcome to Durabl' ) }
				</h1>
				<p className={ styles.subtitle }>
					{ __( 'Protect your WordPress website with Durabl' ) }
				</p>
			</header>
			<div className={ styles.body }>
				<form
					className={ styles.accept }
					method="post"
					action={ adminPostUrl }
				>
					<input type="hidden" name="action" value={ action } />
					<input type="hidden" name="_wpnonce" value={ nonce } />
					<div className={ styles.choices }>
						<label
							className={ styles.choice }
							htmlFor="durabl-setup-terms"
						>
							<Checkbox
								id="durabl-setup-terms"
								name="terms_accepted"
								value="1"
								checked={ termsAccepted }
								onChange={ handleTermsChange }
								required
								filled
							/>
							<span>
								{ createInterpolateElement(
									__(
										'I have read and agree to the <terms>Terms and Conditions</terms>'
									),
									{
										terms: (
											// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text is interpolated.
											<a
												href={ TERMS_URL }
												target="_blank"
												rel="noopener noreferrer"
											/>
										),
									}
								) }
							</span>
						</label>
						<label
							className={ styles.choice }
							htmlFor="durabl-setup-privacy"
						>
							<Checkbox
								id="durabl-setup-privacy"
								name="privacy_accepted"
								value="1"
								checked={ privacyAccepted }
								onChange={ handlePrivacyChange }
								required
								filled
							/>
							<span>
								{ createInterpolateElement(
									__(
										'I have read and acknowledge the <privacy>Privacy Policy</privacy>'
									),
									{
										privacy: (
											// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text is interpolated.
											<a
												href={ PRIVACY_URL }
												target="_blank"
												rel="noopener noreferrer"
											/>
										),
									}
								) }
							</span>
						</label>
					</div>
					<Button
						type="submit"
						size="lg"
						className={ styles.submit }
						disabled={ ! ready }
					>
						{ __( 'Agree & Install Durabl' ) }
					</Button>
				</form>
				<form method="post" action={ adminPostUrl }>
					<input type="hidden" name="action" value={ cancelAction } />
					<input
						type="hidden"
						name="_wpnonce"
						value={ cancelNonce }
					/>
					<Button
						type="submit"
						variant="mutedLink"
						className={ styles.cancel }
					>
						{ __( 'Cancel installation' ) }
					</Button>
				</form>
			</div>
		</Dialog>
	);
};
