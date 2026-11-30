import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { Toggle } from 'components/Toggle';
import { loadPlaceholder } from 'lib/loadPlaceholder';
import { clickableRowProps } from 'lib/rowClick';
import { OWASPSettingCard } from '../OWASPSettingCard';
import { OWASP_SETTING_CARDS, withCurrentOption } from '../../constants';
import { useOWASPConfiguration } from './hooks/useOWASPConfiguration';
import { PageCard } from 'components/PageCard';
import { useScrollToHash } from 'hooks/useScrollToHash';

import styles from './styles.module.css';

// The Dashboard checklist's OWASP step links to `#owasp-mode`: the WAF mode
// card, whose select is what switches OWASP to Blocking.
export const OWASP_MODE_ANCHOR = 'owasp-mode';

const OWASPConfiguration = () => {
	const {
		settings,
		challengeSettings,
		isLoading,
		isError,
		isDisabled,
		isCaptchaPending,
		handleChange,
		handleCaptchaToggle,
		captchaRowAction,
	} = useOWASPConfiguration();

	const placeholder = loadPlaceholder( isError, isLoading );
	const landing = useScrollToHash( OWASP_MODE_ANCHOR, ! isLoading );

	return (
		<>
			{ /* A failed settings read is reported once by the WAF page's
			     `PageErrorBanner`, above the tabs. */ }
			<div className={ styles.cardsFrame }>
				<div className={ styles.cards }>
					<PageCard
						{ ...clickableRowProps( captchaRowAction ) }
						className={ styles.captchaCard }
						title={ __( 'CAPTCHA protection' ) }
						subtitle={ __(
							'Challenge requests that show suspicious behavior'
						) }
						headClassName={ styles.captchaHead }
						titleContainerClassName={ styles.captchaText }
						titleClassName={ styles.captchaTitle }
						subtitleClassName={ classNames(
							styles.captchaSubtitle,
							challengeSettings?.enabled &&
								styles.captchaSubtitleActive
						) }
						actions={
							<Toggle
								active={ !! challengeSettings?.enabled }
								unknown={
									challengeSettings?.enabled === undefined
								}
								disabled={ isCaptchaPending }
								label={ __( 'CAPTCHA protection' ) }
								onClick={ () =>
									handleCaptchaToggle(
										! challengeSettings?.enabled
									)
								}
							/>
						}
					/>
					{ OWASP_SETTING_CARDS.map(
						( { field, title, tooltip, options, fallback } ) => (
							<OWASPSettingCard
								key={ field }
								{ ...( field === 'mode' && {
									id: OWASP_MODE_ANCHOR,
									ref: landing.ref,
									landed: landing.landed,
								} ) }
								title={ title }
								tooltip={ tooltip }
								options={ withCurrentOption(
									options,
									settings?.[ field ] || undefined
								) }
								value={
									settings
										? settings[ field ] || fallback
										: undefined
								}
								placeholder={ placeholder }
								onChange={ handleChange( field ) }
								disabled={ isDisabled }
							/>
						)
					) }
				</div>
			</div>
		</>
	);
};

export default OWASPConfiguration;
