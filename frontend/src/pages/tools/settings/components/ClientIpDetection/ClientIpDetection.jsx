import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { DisabledFieldset } from 'components/DisabledFieldset';
import ErrorBanner from 'components/ErrorBanner';
import { PageCard } from 'components/PageCard';
import { Select } from 'components/Select';
import TagInput from 'components/TagInput';
import { RefreshCwLucideIcon } from 'assets/icons';
import { boardStroke } from '../../../lib/iconStroke';
import { CURRENT_DETECTION_ID } from '../../../constants';
import { useClientIpDetection } from './hooks/useClientIpDetection';
import styles from './styles.module.css';

// Test again's 20px refresh-cw at the board's 1.3px line (Figma 10421:59563).
const TEST_AGAIN_ICON = (
	<RefreshCwLucideIcon size={ 20 } strokeWidth={ boardStroke( 20 ) } />
);

const FieldHead = ( { id, title, subtitle } ) => (
	<div className={ styles.fieldHead }>
		<span id={ id } className={ styles.fieldTitle }>
			{ title }
		</span>
		<span className={ styles.fieldSubtitle }>{ subtitle }</span>
	</div>
);

/**
 * Tools → Settings, Client IP detection (Tools design, Tools-Settings board):
 * which header carries the visitor's address, which proxies are trusted, and
 * what the detection saw.
 */
export const ClientIpDetection = () => {
	const {
		ready,
		view,
		draft,
		proxies,
		isProxyRefused,
		proxiesRefused,
		confirmed,
		loading,
		error,
		detecting,
		setMethod,
		setPreset,
		setProxies,
		handleDetect,
		landing,
		detectedText,
		checkedText,
		detectLabel,
	} = useClientIpDetection();

	return (
		<PageCard
			id={ CURRENT_DETECTION_ID }
			ref={ landing.ref }
			className={ classNames(
				styles.landingTarget,
				landing.landed && styles.landed
			) }
			title={ __( 'Client IP detection' ) }
			subtitle={ __(
				'How Durabl detects visitor IP addresses behind proxies'
			) }
			contentClassName={ styles.content }
		>
			{ /* A failed read is this card's to report (the page banner skips
			     it); the fields stay inert, since their defaults are not this
			     network's settings. */ }
			<ErrorBanner message={ error } flush />
			<DisabledFieldset disabled={ loading || ! ready }>
				<div className={ styles.grid }>
					<div className={ styles.field }>
						<FieldHead
							id="tm-ip-header"
							title={ __( 'Client IP header' ) }
							subtitle={ __(
								'Automatic detection selects a trusted header to reduce IP spoofing risk'
							) }
						/>
						<Select
							size="lg"
							options={ view.options }
							value={ draft.how_get_ips }
							onChange={ setMethod }
							ariaLabelledBy="tm-ip-header"
						/>
					</div>
					<div className={ styles.field }>
						<FieldHead
							id="tm-ip-preset"
							title={ __( 'Proxy or CDN provider' ) }
							subtitle={ __(
								'Use forwarding headers from a configured proxy or CDN'
							) }
						/>
						<Select
							size="lg"
							options={ view.presets || [] }
							value={ draft.trusted_proxy_preset }
							onChange={ setPreset }
							ariaLabelledBy="tm-ip-preset"
						/>
					</div>
					<div className={ styles.rowRule } />
					<div className={ styles.field }>
						<FieldHead
							id="tm-ip-proxies"
							title={ __( 'Trusted proxies' ) }
							subtitle={ __(
								'Additional trusted IP addresses or CIDR ranges'
							) }
						/>
						<TagInput
							variant="silver"
							size="lg"
							value={ proxies }
							onChange={ setProxies }
							placeholder="203.0.113.0/24"
							ariaLabelledBy="tm-ip-proxies"
							ariaInvalid={ proxiesRefused }
							isTagInvalid={ isProxyRefused }
						/>
					</div>
					<div className={ styles.field }>
						<FieldHead
							title={ __( 'Detected IP' ) }
							subtitle={ __(
								'The visitor IP address detected for your current request'
							) }
						/>
						{ /* One grid item, so the subgrid row under the heading holds
						     the box and its note together. */ }
						<div className={ styles.detectedBody }>
							<div className={ styles.detected }>
								<div className={ styles.detectedText }>
									<span className={ styles.detectedValue }>
										{ detectedText }
									</span>
									{ confirmed && (
										<Badge
											tone={ BadgeTones.SUCCESS_SURFACE }
										>
											{ __( 'Working correctly' ) }
										</Badge>
									) }
								</div>
								<div className={ styles.detectedActions }>
									{ checkedText && (
										<span className={ styles.checked }>
											{ checkedText }
										</span>
									) }
									<Button
										variant="secondary"
										size="lg"
										className={ styles.testAgain }
										icon={ TEST_AGAIN_ICON }
										onClick={ handleDetect }
										disabled={ detecting }
									>
										{ detectLabel }
									</Button>
								</div>
							</div>
							<span className={ styles.disclosure }>
								{ __(
									'To verify IP detection, Trafficmind sends a test request to this site. Your site address is shared with Trafficmind for this check.'
								) }
							</span>
						</div>
					</div>
				</div>
			</DisabledFieldset>
		</PageCard>
	);
};
