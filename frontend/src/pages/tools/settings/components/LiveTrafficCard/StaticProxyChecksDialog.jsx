import { __ } from 'lib/i18n';
import { joinSentences } from 'lib/sentences';
import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { PageModal } from 'components/PageModal';
import styles from './styles.module.css';

// What `StaticAssetProxy` reads before it serves a file. Keep every line in step
// with its access checks (`src/RequestLog/CLAUDE.md`, "Apply the supported local
// access checks" and "Unverified rewrite and redirect rules"): the dialog must
// never name a check the proxy does not make, or omit a limit it has.

// Apache directive names: configuration tokens, shown as written, not translated.
const RESTRICTING_DIRECTIVES = [
	'Require',
	'RequireNone',
	'SSLRequire',
	'SSLRequireSSL',
	'SSLVerifyClient require',
	'Deny from',
	'Order allow,deny',
	'Order mutual-failure',
	'AuthType',
];

const SECTIONS = [
	{
		key: 'applied',
		title: __( 'Access rules Durabl applies' ),
		text: __(
			'Durabl reads the .htaccess files from the file’s directory up to the web server’s document root, and does not serve the file when one of these directives restricts it'
		),
		directives: RESTRICTING_DIRECTIVES,
		notes: [
			joinSentences(
				__( 'Require all granted is not a restriction' ),
				__(
					'A matching Files or FilesMatch section can reopen access only for the kind of restriction it unconditionally replaces'
				)
			),
			__(
				'In web.config files, Durabl applies blanket denials in directories inside the WordPress directory'
			),
		],
	},
	{
		key: 'stopped',
		title: __( 'Configuration that stops the proxy for a directory' ),
		text: __(
			'Durabl serves no file below a directory through the proxy when the directory’s .htaccess file:'
		),
		items: [
			__(
				'Cannot be read in full or parsed, for example because it is too large or is a symbolic link'
			),
			__( 'Includes other configuration files' ),
			__(
				'Contains rewrite or redirect rules that Durabl does not recognize'
			),
		],
		notes: [
			joinSentences(
				__(
					'At the document root, this stops the proxy for the whole site'
				),
				__(
					'These files keep their original addresses and are not recorded by Live Traffic'
				)
			),
		],
	},
	{
		key: 'recognized',
		title: __( 'Rewrite rules Durabl recognizes' ),
		text: __( 'These rules do not stop the proxy for their directory:' ),
		items: [
			__( 'The standard WordPress rules, where WordPress writes them' ),
			__(
				'LiteSpeed Cache rules that only set cache hints, where the plugin writes them'
			),
			__(
				'A redirect to HTTPS on the same host, when the server confirms a direct encrypted connection'
			),
			__(
				'Deny rules from Durabl Scanner and LiteSpeed Cache, which refuse only the paths they match'
			),
		],
	},
	{
		key: 'unchecked',
		title: __( 'Rules Durabl does not check' ),
		items: [
			__(
				'web.config files in the WordPress directory itself and above it'
			),
			__( 'IIS (Internet Information Services) URL Rewrite rules' ),
			__(
				'The web server’s main configuration, including every nginx rule'
			),
			__( 'Rules of a reverse proxy or CDN in front of the site' ),
			__( 'Access checks that applications make in their own code' ),
		],
		notes: [
			joinSentences(
				__(
					'Files protected only by these rules may be readable through the proxy'
				),
				__( 'Keep static file logging off if you rely on them' )
			),
		],
	},
];

/**
 * The list of access checks the static file proxy makes before it serves a
 * file, opened from the access-rules note under the static file switches. It
 * holds the detail that note leaves out: the directives, the rules that stop the
 * proxy for a whole directory, the rules it recognizes and what it never reads.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Function} props.onClose
 */
export const StaticProxyChecksDialog = ( { open, onClose } ) => (
	<PageModal
		open={ open }
		onClose={ onClose }
		title={ __( 'What Durabl checks' ) }
		subtitle={ __(
			'How Durabl decides whether to serve a file through the static file proxy'
		) }
		width="100%"
		maxWidth={ 640 }
		closeButton
		divided
		footer={
			<Button variant="secondary" onClick={ onClose }>
				{ __( 'Close' ) }
			</Button>
		}
	>
		<div className={ styles.checks }>
			{ SECTIONS.map( ( section ) => (
				<section key={ section.key } className={ styles.checkSection }>
					<h3 className={ styles.checkTitle }>{ section.title }</h3>
					{ section.text && (
						<p className={ styles.checkText }>{ section.text }</p>
					) }
					{ section.directives && (
						<div className={ styles.checkDirectives }>
							{ section.directives.map( ( directive ) => (
								<Badge
									key={ directive }
									tone={ BadgeTones.SILVER }
									size="sm"
								>
									{ directive }
								</Badge>
							) ) }
						</div>
					) }
					{ section.items && (
						<ul className={ styles.checkList }>
							{ section.items.map( ( item ) => (
								<li key={ item }>{ item }</li>
							) ) }
						</ul>
					) }
					{ section.notes?.map( ( note ) => (
						<p key={ note } className={ styles.checkNote }>
							{ note }
						</p>
					) ) }
				</section>
			) ) }
		</div>
	</PageModal>
);
