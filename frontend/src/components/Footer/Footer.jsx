import { __ } from 'lib/i18n';
import { PRIVACY_URL, SITE, TERMS_URL } from 'lib/durablSite';
import {
	FooterChoiceIcon,
	LinkedinSquareIcon,
	WordpressIcon,
} from 'assets/icons';
import durablLogoLight from 'assets/brand/DurablLight.svg';
import trafficmindLogoLight from 'assets/brand/TrafficmindLight.svg';
import trafficmindLogoMono from 'assets/brand/TrafficmindMono.svg';
import apexGuardLogoLight from 'assets/brand/ApexGuardLight.svg';
import {
	FadpMark,
	Iso27001Mark,
	PciDssMark,
	Soc2Mark,
	HipaaMark,
	GdprMark,
} from 'assets/brand/footer/ComplianceMarks';
import compliance from 'assets/brand/footer/compliance.module.css';
import styles from './styles.module.css';

const ZEFIX_URL = 'https://zefix.ch/en/search/entity/list/firm/1662996';
const TRAFFICMIND_URL = 'https://trafficmind.com/';
const STATUS_URL = 'https://status.trafficmind.com/';
const APEXGUARD_URL = 'https://www.apexguard.com/';
const CONTACT_URL = 'https://trafficmind.com/contact-us/';
const HELPDESK_URL = 'mailto:helpdesk@durabl.net';
const DOCS_URL = 'https://docs.durabl.net/';
// The plugin's own page in the WordPress.org Plugin Directory, the address its slug reserves.
const WORDPRESS_ORG_URL = 'https://wordpress.org/plugins/durabl/';
const TRAFFICMIND_DOCS_URL = 'https://docs.trafficmind.com/';

// A web link (an absolute http(s) URL) leaves the admin, so it opens in a new
// tab. Every other href stays in the current tab: a mailto link opens the mail
// client and would leave an empty tab behind, and a placeholder `#` points at
// the current screen and would only open a second copy of it.
const newTab = ( href ) =>
	/^https?:\/\//i.test( href )
		? { target: '_blank', rel: 'noopener noreferrer' }
		: {};

const DOCS_LINKS = [
	{
		key: 'install',
		label: __( 'Install Durabl' ),
		href: `${ DOCS_URL }get-started/install`,
	},
	{
		key: 'firewall',
		label: __( 'Firewall' ),
		href: `${ DOCS_URL }security/firewall/overview`,
	},
	{
		key: 'rule-builder',
		label: __( 'Rule Builder' ),
		href: `${ DOCS_URL }reference/rule-builder`,
	},
	{
		key: 'troubleshooting',
		label: __( 'Troubleshooting' ),
		href: `${ DOCS_URL }troubleshooting/locked-out`,
	},
];

const COMPANY_LINKS = [
	{ key: 'why', label: __( 'Why Durabl' ), href: `${ SITE }/why-durabl/` },
	{ key: 'pricing', label: __( 'Pricing' ), href: `${ SITE }/pricing/` },
	{ key: 'about', label: __( 'About' ), href: `${ SITE }/about-us/` },
	{
		key: 'contact',
		label: __( 'Contact' ),
		href: HELPDESK_URL,
	},
];

const PARTNER_LINKS = [
	{
		key: 'partner',
		label: __( 'Partner with Trafficmind' ),
		href: `${ TRAFFICMIND_URL }partners/`,
	},
	{
		key: 'about',
		label: __( 'About' ),
		href: `${ TRAFFICMIND_URL }about-us/`,
	},
	{ key: 'docs', label: __( 'Docs' ), href: TRAFFICMIND_DOCS_URL },
];

const APEXGUARD_LINKS = [
	{
		key: 'vpn',
		label: __( 'Enterprise VPN' ),
		href: `${ APEXGUARD_URL }why-apexguard/enterprise-grade-security/`,
	},
	{ key: 'about', label: __( 'About' ), href: `${ APEXGUARD_URL }about-us/` },
	{
		key: 'downloads',
		label: __( 'Downloads' ),
		href: `${ APEXGUARD_URL }downloads/`,
	},
];

const BADGES = [
	{ key: 'fadp', label: __( 'FADP' ), Mark: FadpMark },
	{ key: 'iso27001', label: __( 'ISO 27001' ), Mark: Iso27001Mark },
	{ key: 'pcidss', label: __( 'PCI DSS' ), Mark: PciDssMark },
	{ key: 'soc2', label: __( 'SOC 2' ), Mark: Soc2Mark },
	{ key: 'hipaa', label: __( 'HIPAA' ), Mark: HipaaMark },
	{ key: 'gdpr', label: __( 'GDPR' ), Mark: GdprMark },
];

// The PCI DSS and SOC 2 marks paint their tile with a gradient defined inside
// their own SVG, handed over as a custom property like on the landing.
const MARK_STYLES = {
	pcidss: { '--footer-compliance-fill': 'url(#footer-compliance-fill-4)' },
	soc2: { '--footer-compliance-fill': 'url(#footer-compliance-fill-5)' },
};

const LEGAL_LINKS = [
	{
		key: 'privacy',
		label: __( 'Privacy Policy' ),
		href: PRIVACY_URL,
	},
	{
		key: 'terms',
		label: __( 'Terms & Conditions' ),
		href: TERMS_URL,
	},
	{
		key: 'security',
		label: __( 'Report security issues' ),
		href: CONTACT_URL,
	},
];

const SOCIAL = [
	{
		key: 'linkedin',
		label: __( 'LinkedIn' ),
		href: 'https://www.linkedin.com/company/trafficmind',
		Icon: LinkedinSquareIcon,
	},
	{
		key: 'wordpress',
		label: __( 'WordPress' ),
		href: WORDPRESS_ORG_URL,
		Icon: WordpressIcon,
	},
];

const LinkList = ( { links, children } ) => (
	<ul className={ styles.links }>
		{ children }
		{ links.map( ( link ) => (
			<li key={ link.key }>
				<a
					className={ styles.link }
					href={ link.href }
					{ ...newTab( link.href ) }
				>
					{ link.label }
				</a>
			</li>
		) ) }
	</ul>
);

const PrivacyChoices = () => (
	<a
		className={ styles.choices }
		href={ PRIVACY_URL }
		{ ...newTab( PRIVACY_URL ) }
	>
		<FooterChoiceIcon
			className={ styles.choicesIcon }
			aria-hidden="true"
			focusable="false"
		/>
		{ __( 'Your privacy choices' ) }
	</a>
);

export const Footer = () => (
	<footer className={ styles.footer }>
		<div className={ styles.body }>
			<nav className={ styles.columns } aria-label={ __( 'Footer' ) }>
				<div className={ `${ styles.column } ${ styles.docsColumn }` }>
					<h2 className={ styles.columnTitle }>
						<a
							className={ styles.columnTitleLink }
							href={ DOCS_URL }
							{ ...newTab( DOCS_URL ) }
						>
							{ __( 'Docs' ) }
						</a>
					</h2>
					<LinkList links={ DOCS_LINKS } />
				</div>

				<div
					className={ `${ styles.column } ${ styles.companyColumn }` }
				>
					<h2 className={ styles.columnTitle }>
						{ __( 'Company' ) }
					</h2>
					<LinkList links={ COMPANY_LINKS } />
				</div>

				<div
					className={ `${ styles.column } ${ styles.partnersColumn }` }
				>
					<h2 className={ styles.columnTitle }>
						{ __( 'Partners' ) }
					</h2>
					<LinkList links={ PARTNER_LINKS }>
						<li className={ styles.partner }>
							<a
								className={ styles.partnerLogo }
								href={ TRAFFICMIND_URL }
								{ ...newTab( TRAFFICMIND_URL ) }
							>
								<img
									src={ trafficmindLogoMono }
									width={ 135 }
									height={ 19 }
									alt="Trafficmind"
								/>
							</a>
							<a
								className={ styles.status }
								href={ STATUS_URL }
								{ ...newTab( STATUS_URL ) }
							>
								<span
									className={ styles.statusDot }
									aria-hidden="true"
								/>
								{ __( 'Status' ) }
							</a>
						</li>
					</LinkList>
				</div>

				<div className={ `${ styles.column } ${ styles.apexColumn }` }>
					<h2 className={ styles.columnTitle }>
						<a
							className={ styles.partnerLogo }
							href={ APEXGUARD_URL }
							{ ...newTab( APEXGUARD_URL ) }
						>
							<img
								src={ apexGuardLogoLight }
								width={ 74 }
								height={ 27 }
								alt="ApexGuard"
							/>
						</a>
					</h2>
					<LinkList links={ APEXGUARD_LINKS } />
				</div>
			</nav>

			<div className={ styles.lower }>
				<ul className={ styles.badges }>
					{ BADGES.map( ( { key, label, Mark } ) => (
						<li
							key={ key }
							className={ `${ styles.badge } ${ compliance.card }` }
							data-compliance={ key }
						>
							<span
								className={ compliance.mark }
								style={ MARK_STYLES[ key ] }
								aria-hidden="true"
							>
								<Mark />
							</span>
							<span className={ styles.badgeLabel }>
								{ label }
							</span>
						</li>
					) ) }
				</ul>

				<div className={ styles.bottom }>
					<div className={ styles.company }>
						<div className={ styles.brand }>
							<a
								href={ `${ SITE }/` }
								className={ styles.logo }
								{ ...newTab( SITE ) }
							>
								<img
									className={ styles.logoImage }
									src={ durablLogoLight }
									width={ 107 }
									height={ 30 }
									alt="Durabl"
								/>
							</a>
							<a
								href={ TRAFFICMIND_URL }
								className={ styles.trafficmind }
								{ ...newTab( TRAFFICMIND_URL ) }
							>
								<img
									className={ styles.logoImage }
									src={ trafficmindLogoLight }
									width={ 164 }
									height={ 23 }
									alt="Trafficmind"
								/>
							</a>
						</div>

						<address className={ styles.address }>
							{ __( 'TMN Société Anonyme, TVA' ) }{ ' ' }
							<a
								className={ styles.vat }
								href={ ZEFIX_URL }
								{ ...newTab( ZEFIX_URL ) }
							>
								CHE-256.320.417
							</a>
							<br />
							{ __(
								'Rue du Grand-Chêne 5, 1003 Lausanne, Switzerland'
							) }
						</address>
					</div>

					<div className={ styles.meta }>
						<div className={ styles.legal }>
							<span className={ styles.copyright }>
								{ __( '© Durabl, 2026' ) }
							</span>
							{ LEGAL_LINKS.map( ( link ) => (
								<a
									key={ link.key }
									className={ styles.legalLink }
									href={ link.href }
									{ ...newTab( link.href ) }
								>
									{ link.label }
								</a>
							) ) }
							<PrivacyChoices />
						</div>
						<div className={ styles.social }>
							{ SOCIAL.map( ( { key, label, href, Icon } ) => (
								<a
									key={ key }
									className={ styles.socialLink }
									href={ href }
									{ ...newTab( href ) }
									aria-label={ label }
								>
									<Icon
										aria-hidden="true"
										focusable="false"
									/>
								</a>
							) ) }
						</div>
					</div>
				</div>
			</div>
		</div>
	</footer>
);
