import { __ } from 'lib/i18n';

import { CodeSnippet } from './CodeSnippet';
import {
	ACTION_INSTALL,
	ACTION_ROLLBACK,
	APACHE_AUTH_MERGING,
	APACHE_BEGIN,
	APACHE_END,
	APACHE_RELOAD,
	NGINX_FIND_INCLUDES,
	NGINX_INCLUDE_LINE,
	NGINX_MAP_PATH,
	NGINX_RELOAD,
	NGINX_REMOVE_FILES,
	NGINX_SNIPPET_PATH,
	SERVER_APACHE,
	SERVER_NGINX,
} from './originProtectionConfig';

import styles from './styles.module.css';

// Printed above a shell command rather than a file path.
const SHELL = '$ shell';

// Labels for a snippet that goes into a config the operator already has.
const SERVER_BLOCK = 'server { … }';
const HTACCESS = '.htaccess';

// ── Steps shared between halves ────────────────────────────────────────────

const nginxReload = () => ( {
	title: __( 'Validate the configuration and reload nginx' ),
	description: __(
		'Reload nginx only after configuration validation succeeds. If validation fails, correct the errors before reloading.'
	),
	extra: <CodeSnippet code={ NGINX_RELOAD } label={ SHELL } />,
} );

const apacheReload = () => ( {
	title: __( 'Reload Apache if you updated its server configuration' ),
	description: __(
		'Changes to .htaccess typically apply without a reload. Server configuration changes require validation and reload. The service name may be httpd instead of apache2.'
	),
	extra: <CodeSnippet code={ APACHE_RELOAD } label={ SHELL } />,
} );

const VERIFY_INSTALLED = __(
	'Run these commands from another computer, with SERVER_IP replaced by your server’s IP address. Each line should print 403, which means direct requests are now blocked. A 000 result means the connection failed and does not by itself confirm that the rules are working. Then open your site as usual: it should load normally'
);

// Each server has its own wrong outcome to explain, below the commands.
const verifyInstalled = ( cfg, after ) => ( {
	title: __( 'Check that it works' ),
	description: VERIFY_INSTALLED,
	after,
	extra: <CodeSnippet code={ cfg.verifyCommand } label={ SHELL } />,
} );

const verifyRolledBack = ( cfg ) => ( {
	title: __( 'Verify that direct access is restored' ),
	description: __(
		'Run the checks again and confirm that neither response is HTTP 403.'
	),
	extra: <CodeSnippet code={ cfg.verifyCommand } label={ SHELL } />,
} );

// ── nginx ──────────────────────────────────────────────────────────────────

const nginxInstall = ( cfg ) => [
	{
		title: __( 'Create the allowed IP address list' ),
		description: __(
			'Run this command: it creates the file. On most servers nginx reads this folder automatically. If your nginx.conf does not include conf.d/*.conf, paste the lines between the two EOF lines into the http { } section of nginx.conf instead. Trafficmind IP addresses can change. If they do, run the command again with the current list from this page, then check the configuration and reload nginx'
		),
		extra: (
			<CodeSnippet code={ cfg.nginxWriteMap } label={ NGINX_MAP_PATH } />
		),
	},
	{
		title: __( 'Create the blocking rule' ),
		description: __(
			'Run these commands: they create the folder and a second file that blocks every request not coming from an allowed address'
		),
		extra: (
			<CodeSnippet
				code={ cfg.nginxWriteSnippet }
				label={ NGINX_SNIPPET_PATH }
			/>
		),
	},
	{
		title: __( 'Find your site’s configuration' ),
		description: __(
			'Run this command. It prints the file and line where each server { } block of your site is. There are usually two: one for HTTP and one for HTTPS. If you manage nginx through a hosting panel (Plesk, cPanel, …), add the line in the panel’s nginx settings for the site instead: the panel overwrites these files'
		),
		extra: <CodeSnippet code={ cfg.nginxFindServers } label={ SHELL } />,
	},
	{
		title: __( 'Turn the rule on for your site' ),
		description: __(
			'Open each file the command found and add the include line to every server { } block of your site, as the block’s first line, right after server {. It must come before any if, return or rewrite line (certbot puts its redirect above server_name), and not inside location { }. The example shows where. The copy button copies only the line you need'
		),
		extra: (
			<CodeSnippet
				code={ cfg.nginxServerExample }
				copyText={ NGINX_INCLUDE_LINE }
				label={ SERVER_BLOCK }
			/>
		),
	},
	nginxReload(),
	verifyInstalled(
		cfg,
		__(
			'If a line prints 301, the include line in that server { } block sits below a redirect. Move it up to the first line of the block, right after server {'
		)
	),
];

const nginxRollback = ( cfg ) => [
	{
		title: __( 'Remove the nginx include directives' ),
		description: __(
			'Locate and remove the added include directives before deleting their referenced files. Otherwise, nginx configuration validation may fail.'
		),
		extra: (
			<div className={ styles.snippets }>
				<CodeSnippet code={ NGINX_FIND_INCLUDES } label={ SHELL } />
				<CodeSnippet
					code={ NGINX_INCLUDE_LINE }
					label={ SERVER_BLOCK }
				/>
			</div>
		),
	},
	{
		title: __( 'Delete the origin protection configuration files' ),
		description: __(
			'The allowed IP address list and access restriction rules'
		),
		extra: <CodeSnippet code={ NGINX_REMOVE_FILES } label={ SHELL } />,
	},
	nginxReload(),
	verifyRolledBack( cfg ),
];

// ── Apache ─────────────────────────────────────────────────────────────────

const apacheInstall = ( cfg ) => [
	{
		title: __( 'Add the rules' ),
		description: __(
			'Paste the whole block at the very top of the .htaccess file in your WordPress folder, including the BEGIN and END lines. They mark what to remove when you roll back. If you manage the Apache configuration yourself, you can put the block in the site’s <Directory> section instead. Trafficmind IP addresses can change. If they do, replace the block between the BEGIN and END lines with the current one from this page. If you added the rules to Apache’s configuration instead of .htaccess, reload Apache after updating them'
		),
		after: __(
			'If Apache returns HTTP 500 after editing .htaccess, remove the new rules and review the server error log. Apply access restrictions in the virtual host configuration if .htaccess is unsupported. Verify IPv6 support before changing address rules.'
		),
		extra: (
			<CodeSnippet code={ cfg.apacheBlock } label={ cfg.htaccessPath } />
		),
	},
	{
		title: __( 'Find additional .htaccess access rules' ),
		description: __(
			'Access rules in subfolders may affect the protection. Use the command to locate additional .htaccess files and review their rules.'
		),
		extra: <CodeSnippet code={ cfg.apacheFindNested } label={ SHELL } />,
	},
	{
		title: __( 'Preserve protection for subfolders' ),
		description: __(
			'Add the specified directive to each applicable .htaccess file. Review and update legacy access directives before combining them with Apache 2.4 Require rules.'
		),
		extra: <CodeSnippet code={ APACHE_AUTH_MERGING } label={ HTACCESS } />,
	},
	apacheReload(),
	verifyInstalled(
		cfg,
		__(
			'If direct-origin requests still succeed, review whether Apache is applying .htaccess and whether earlier proxy or allow rules override the restrictions. Move the rules to the virtual host configuration if required.'
		)
	),
];

const apacheRollback = ( cfg ) => [
	{
		title: __( 'Remove the rules' ),
		description: __(
			'Remove the entire block between BEGIN Trafficmind Origin Protection and END Trafficmind Origin Protection, including both marker lines.'
		),
		extra: (
			<CodeSnippet
				code={ `${ APACHE_BEGIN }\n…\n${ APACHE_END }` }
				copyText={ APACHE_BEGIN }
				label={ cfg.htaccessPath }
			/>
		),
	},
	{
		title: __( 'Remove additional directives (optional)' ),
		description: __(
			'Remove the additional directives from subfolder .htaccess files if they are no longer needed.'
		),
		extra: <CodeSnippet code={ APACHE_AUTH_MERGING } label={ HTACCESS } />,
	},
	apacheReload(),
	verifyRolledBack( cfg ),
];

const STEPS = {
	[ SERVER_NGINX ]: {
		[ ACTION_INSTALL ]: nginxInstall,
		[ ACTION_ROLLBACK ]: nginxRollback,
	},
	[ SERVER_APACHE ]: {
		[ ACTION_INSTALL ]: apacheInstall,
		[ ACTION_ROLLBACK ]: apacheRollback,
	},
};

/**
 * The `Stepper` rows for one server and one half. Render composition only: the
 * text of every config and command arrives in `cfg`, built by the business hook
 * from the pure `originProtectionConfig.js`.
 *
 * @param {string} server {@link SERVER_NGINX} or {@link SERVER_APACHE}
 * @param {string} action {@link ACTION_INSTALL} or {@link ACTION_ROLLBACK}
 * @param {Object} cfg    config and command text from `useOriginProtection`
 * @return {Array} steps for `Stepper`
 */
export const originProtectionSteps = ( server, action, cfg ) =>
	STEPS[ server ][ action ]( cfg );
