import { formatDateTimeStamp } from 'lib/dates';
import { __ } from 'lib/i18n';
import { ISSUE_TYPE, isMonitoringFinding } from '../../../constants';

const FILE_COMPONENT_LABELS = {
	[ ISSUE_TYPE.CORE_FILE ]: __( 'Core' ),
	[ ISSUE_TYPE.PLUGIN_FILE ]: __( 'Plugin' ),
	[ ISSUE_TYPE.THEME_FILE ]: __( 'Theme' ),
};

// A signature finding on a site without Deep File Inspection: the server withheld the
// matched text and the signature's description (`context.details_locked`), and one row
// stands in their place (`locked`, drawn as the Premium pill by `IssueDetails`).
const lockedDetailsField = () => ( {
	label: __( 'Match details' ),
	value: __( 'Available with Deep File Inspection' ),
	locked: true,
} );

export const buildDetailFields = ( issue ) => {
	const ctx = issue.context ?? {};
	const fields = [];

	// Type-independent, and first: a finding produced while inspecting one site of a
	// network carries that site, and without it a post id or an option name names
	// nothing a network administrator can act on. Absent on single-site and on every
	// finding about the installation itself (a file, a PHP version, an account).
	if ( ctx.site_name || ctx.site_url ) {
		fields.push( {
			label: __( 'Site' ),
			value: ctx.site_name || ctx.site_url,
		} );
	}

	switch ( issue.type ) {
		case ISSUE_TYPE.CORE_FILE:
		case ISSUE_TYPE.PLUGIN_FILE:
		case ISSUE_TYPE.THEME_FILE: {
			if ( ctx.real_file ) {
				fields.push( {
					label: __( 'Filename' ),
					value: ctx.real_file,
				} );
			}
			fields.push( {
				label: __( 'File type' ),
				value: FILE_COMPONENT_LABELS[ issue.type ],
			} );
			if ( ctx.c_name && issue.type !== ISSUE_TYPE.CORE_FILE ) {
				fields.push( {
					label: __( 'Component' ),
					value: [ ctx.c_name, ctx.c_version ]
						.filter( Boolean )
						.join( ' ' ),
				} );
			}
			break;
		}

		case ISSUE_TYPE.MALWARE: {
			if ( ctx.real_file ) {
				fields.push( {
					label: __( 'Filename' ),
					value: ctx.real_file,
				} );
			}
			if ( ctx.c_name ) {
				fields.push( {
					label: __( 'Component' ),
					value: ctx.c_version
						? `${ ctx.c_name } ${ ctx.c_version }`
						: ctx.c_name,
				} );
			}
			if ( ctx.details_locked ) {
				fields.push( lockedDetailsField() );
			} else if ( ctx.matched_text ) {
				fields.push( {
					label: __( 'Matched text' ),
					value: ctx.matched_text,
				} );
			}
			if ( ctx.pattern ) {
				fields.push( {
					label: __( 'Pattern matched' ),
					value: ctx.pattern,
				} );
			}
			break;
		}

		case ISSUE_TYPE.UNSCANNED_FILE: {
			if ( ctx.real_file ) {
				fields.push( {
					label: __( 'Filename' ),
					value: ctx.real_file,
				} );
			}
			if ( ctx.c_name ) {
				fields.push( {
					label: __( 'Component' ),
					value: [ ctx.c_name, ctx.c_version ]
						.filter( Boolean )
						.join( ' ' ),
				} );
			}
			break;
		}

		case ISSUE_TYPE.BAD_POST_TITLE:
		case ISSUE_TYPE.SUSPICIOUS_CONTENT: {
			if ( ctx.comment_id ) {
				fields.push( {
					label: __( 'Comment' ),
					value: `#${ ctx.comment_id }`,
				} );
				if ( ctx.post_id ) {
					fields.push( {
						label: __( 'In post' ),
						value: `#${ ctx.post_id }`,
					} );
				}
			} else if ( ctx.post_id || ctx.post_title ) {
				fields.push( {
					label: __( 'Post' ),
					value: ctx.post_title || `#${ ctx.post_id }`,
				} );
				if ( ctx.post_type ) {
					fields.push( {
						label: __( 'Post type' ),
						value: ctx.post_type,
					} );
				}
				if ( ctx.edit_url ) {
					fields.push( {
						label: __( 'Edit' ),
						value: ctx.edit_url,
						href: ctx.edit_url,
					} );
				}
			} else if ( ctx.option_name ) {
				fields.push( {
					label: __( 'Option name' ),
					value: ctx.option_name,
				} );
			}
			if ( ctx.details_locked ) {
				fields.push( lockedDetailsField() );
			} else if ( ctx.matched_text ) {
				fields.push( {
					label: __( 'Matched text' ),
					value: ctx.matched_text,
				} );
			}
			break;
		}

		case ISSUE_TYPE.BLOCKLISTED_URL: {
			if ( ctx.source ) {
				fields.push( {
					label: __( 'Source' ),
					value: ctx.source,
				} );
			}
			if ( ctx.post_title || ctx.post_id ) {
				fields.push( {
					label: __( 'Post' ),
					value: ctx.post_title || `#${ ctx.post_id }`,
				} );
			} else if ( ctx.comment_id ) {
				fields.push( {
					label: __( 'Comment' ),
					value: `#${ ctx.comment_id }`,
				} );
			} else if ( ctx.option_name ) {
				fields.push( {
					label: __( 'Option name' ),
					value: ctx.option_name,
				} );
			}
			if ( ctx.matched_domain ) {
				fields.push( {
					label: __( 'Matched domain' ),
					value: ctx.matched_domain,
				} );
			}
			if ( ctx.matched_url ) {
				// Intentionally not a link: the URL is on the blocklist, so the
				// admin must not be invited to open it with one click.
				fields.push( {
					label: __( 'Matched URL' ),
					value: ctx.matched_url,
				} );
			}
			if ( ctx.edit_link ) {
				fields.push( {
					label: __( 'Edit' ),
					value: ctx.edit_link,
					href: ctx.edit_link,
				} );
			}
			break;
		}

		case ISSUE_TYPE.BLOCKLISTED_FILE_URL: {
			if ( ctx.real_file || ctx.file ) {
				fields.push( {
					label: __( 'Filename' ),
					value: ctx.file || ctx.real_file,
				} );
			}
			if ( ctx.matched_domain ) {
				fields.push( {
					label: __( 'Matched domain' ),
					value: ctx.matched_domain,
				} );
			}
			if ( ctx.matched_url ) {
				// Intentionally not a link: the URL is on the blocklist, so the
				// admin must not be invited to open it with one click.
				fields.push( {
					label: __( 'Matched URL' ),
					value: ctx.matched_url,
				} );
			}
			break;
		}

		case ISSUE_TYPE.PUBLIC_FILE:
		case ISSUE_TYPE.DIRECTORY_LISTING: {
			if ( ctx.url ) {
				fields.push( {
					label: __( 'URL' ),
					value: ctx.url,
					href: ctx.url,
				} );
			}
			break;
		}

		case ISSUE_TYPE.WEAK_PASSWORD: {
			if ( ctx.user_login ) {
				fields.push( {
					label: __( 'Login name' ),
					value: ctx.user_login,
				} );
			}
			if ( ctx.roles ) {
				fields.push( {
					label: __( 'Roles' ),
					value: Array.isArray( ctx.roles )
						? ctx.roles.join( ', ' )
						: String( ctx.roles ),
				} );
			}
			break;
		}

		case ISSUE_TYPE.PHP_OUTDATED: {
			if ( ctx.php_version ) {
				fields.push( {
					label: __( 'PHP version' ),
					value: ctx.php_version,
				} );
			}
			break;
		}

		case ISSUE_TYPE.CORE_UPDATE: {
			if ( ctx.c_version ) {
				fields.push( {
					label: __( 'Current WordPress version' ),
					value: ctx.c_version,
				} );
			}
			if ( ctx.available ) {
				fields.push( {
					label: __( 'New WordPress version' ),
					value: ctx.available,
				} );
			}
			break;
		}

		case ISSUE_TYPE.PLUGIN_UPDATE:
		case ISSUE_TYPE.THEME_UPDATE: {
			const isPlugin = issue.type === ISSUE_TYPE.PLUGIN_UPDATE;
			if ( ctx.c_name ) {
				fields.push( {
					label: isPlugin ? __( 'Plugin name' ) : __( 'Theme name' ),
					value: ctx.c_name,
				} );
			}
			if ( ctx.c_version ) {
				fields.push( {
					label: isPlugin
						? __( 'Current plugin version' )
						: __( 'Current theme version' ),
					value: ctx.c_version,
				} );
			}
			if ( ctx.available ) {
				fields.push( {
					label: isPlugin
						? __( 'New plugin version' )
						: __( 'New theme version' ),
					value: ctx.available,
				} );
			}
			break;
		}

		case ISSUE_TYPE.INACTIVE_PLUGIN:
		case ISSUE_TYPE.INACTIVE_THEME: {
			const isPlugin = issue.type === ISSUE_TYPE.INACTIVE_PLUGIN;
			if ( ctx.c_name ) {
				fields.push( {
					label: isPlugin ? __( 'Plugin name' ) : __( 'Theme name' ),
					value: ctx.c_name,
				} );
			}
			if ( ctx.c_version ) {
				fields.push( {
					label: __( 'Installed version' ),
					value: ctx.c_version,
				} );
			}
			break;
		}

		case ISSUE_TYPE.SUSPICIOUS_USER: {
			if ( ctx.user_login ) {
				fields.push( {
					label: __( 'Login name' ),
					value: ctx.user_login,
				} );
			}
			if ( ctx.admin_email ) {
				fields.push( {
					label: __( 'Admin email' ),
					value: ctx.admin_email,
				} );
			}
			if ( ctx.count !== undefined ) {
				fields.push( {
					label: __( 'Count' ),
					value: String( ctx.count ),
				} );
			}
			if ( ctx.days_inactive !== undefined ) {
				fields.push( {
					label: __( 'Days inactive' ),
					value: String( ctx.days_inactive ),
				} );
			}
			break;
		}

		case ISSUE_TYPE.CONFIG_ISSUE: {
			if ( ctx.remote_addr ) {
				fields.push( {
					label: __( 'Remote address' ),
					value: ctx.remote_addr,
				} );
			}
			if ( ctx.default_role ) {
				fields.push( {
					label: __( 'Default role' ),
					value: ctx.default_role,
				} );
			}
			if ( ctx.siteurl ) {
				fields.push( {
					label: __( 'Site URL' ),
					value: ctx.siteurl,
				} );
			}
			if ( ctx.home ) {
				fields.push( {
					label: __( 'Home URL' ),
					value: ctx.home,
				} );
			}
			if ( ctx.missing?.length ) {
				fields.push( {
					label: __( 'Missing keys' ),
					value: ctx.missing.join( ', ' ),
				} );
			}
			if ( ctx.keys?.length ) {
				fields.push( {
					label: __( 'Affected keys' ),
					value: ctx.keys.join( ', ' ),
				} );
			}
			break;
		}

		case ISSUE_TYPE.VERSION_DISCLOSURE:
		case ISSUE_TYPE.SECURITY_HEADER: {
			if ( ctx.value ) {
				fields.push( {
					label: __( 'Current value' ),
					value: ctx.value,
				} );
			}
			break;
		}

		default:
			break;
	}

	// An AI analysis result shows when it was analyzed: a per-file verdict its
	// own analysis time, a preview summary its window's start.
	if ( ctx.ai_generated && ctx.analyzed_at ) {
		fields.push( {
			label: __( 'Analyzed at' ),
			value: formatDateTimeStamp( ctx.analyzed_at ),
		} );
	}

	// Skip the long_message "Details" summary for CVE issues — the Affected
	// CVEs cards below already carry the detail (Figma omits it there).
	if ( issue.long_message && ! issue.context?.vulnerabilities?.length ) {
		fields.push( {
			label: __( 'Details' ),
			value: issue.long_message,
		} );
	}

	return fields;
};

export const getIssueActions = ( issue ) => {
	const ctx = issue.context ?? {};
	const actions = [];
	// A background finding has the file actions (view, differences, repair, delete) —
	// addressed by its own id — but no run to mark fixed in, and Block access and
	// Rename user act on a scan's findings; it is ignored from the actions menu.
	const monitoring = isMonitoringFinding( issue );

	if ( ctx.can_view ) {
		actions.push( {
			id: 'view_file',
			label: __( 'View file' ),
			variant: 'primary',
		} );
	}
	if ( ctx.can_diff ) {
		actions.push( {
			id: 'view_diff',
			label: __( 'View differences' ),
			variant: 'primary',
		} );
	}
	if ( ctx.can_fix ) {
		actions.push( {
			id: 'repair_file',
			label: __( 'Repair file' ),
			variant: 'primary',
		} );
	}
	if ( ! monitoring && ctx.can_block ) {
		actions.push( {
			id: 'block_access',
			label: __( 'Block access' ),
			variant: 'primary',
		} );
	}
	if ( ! monitoring && ctx.can_rename ) {
		actions.push( {
			id: 'rename_user',
			label: __( 'Rename user' ),
			variant: 'primary',
		} );
	}
	// The preview summary names no file, so there is nothing to have fixed;
	// deleting it would also leave a subscription no summary to replace.
	if ( ! monitoring && issue.type !== ISSUE_TYPE.REMOTE_ANALYSIS_PREVIEW ) {
		actions.push( {
			id: 'mark_fixed',
			label: __( 'Mark as fixed' ),
			variant: 'secondary',
		} );
	}
	if ( ctx.can_delete ) {
		actions.push( {
			id: 'delete_file',
			label: __( 'Delete file' ),
			variant: 'danger',
		} );
	}

	return actions;
};
