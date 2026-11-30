import { __, _n, sprintf } from 'lib/i18n';

import { ArrowRightIcon, RocketIcon, XIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { IconButton } from 'components/IconButton';
import { ProgressBar } from 'components/ProgressBar';
import { useOnboardingBanner } from './hooks/useOnboardingBanner';

import styles from './banner.module.css';

/**
 * @param {Object}   props
 * @param {Function} props.onReviewSetup "Review setup" — opens the full setup steps.
 */
export const OnboardingBanner = ( { onReviewSetup } ) => {
	const { visible, progress, remaining, busy, handleDismiss } =
		useOnboardingBanner();

	if ( ! visible ) {
		return null;
	}

	return (
		<section
			className={ styles.banner }
			aria-labelledby="tm-onboarding-banner-title"
		>
			<div className={ styles.intro }>
				<span className={ styles.iconTile } aria-hidden="true">
					<RocketIcon size={ 24 } />
				</span>
				<div className={ styles.text }>
					<h2
						id="tm-onboarding-banner-title"
						className={ styles.title }
					>
						{ __( 'Set up Durabl' ) }
					</h2>
					<p className={ styles.subtitle }>
						{ sprintf(
							/* translators: %d: number of setup steps left */
							_n(
								'Complete %d step to enable protection',
								'Complete %d steps to enable protection',
								remaining
							),
							remaining
						) }
					</p>
				</div>
			</div>
			<div className={ styles.actions }>
				<div className={ styles.progress }>
					<ProgressBar
						className={ styles.track }
						fillClassName={ styles.fill }
						value={ progress.done }
						max={ progress.total }
					/>
					<span className={ styles.progressText }>
						{ sprintf(
							/* translators: 1: steps done, 2: steps in total */
							__( '%1$d of %2$d done' ),
							progress.done,
							progress.total
						) }
					</span>
				</div>
				<Button
					size="lg"
					className={ styles.reviewButton }
					onClick={ onReviewSetup }
					trailingIcon={
						<ArrowRightIcon width={ 20 } height={ 20 } />
					}
				>
					{ __( 'Review setup' ) }
				</Button>
				<IconButton
					className={ styles.close }
					label={ __( 'Close setup checklist' ) }
					onClick={ handleDismiss }
					disabled={ busy }
				>
					<XIcon size={ 20 } />
				</IconButton>
			</div>
		</section>
	);
};
