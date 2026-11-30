import { __ } from 'lib/i18n';
import { Note } from 'components/Note';

/**
 * Under an XML-RPC row while Site hardening's "Disable XML-RPC" is on: that
 * switch turns every XML-RPC method off. The row stays editable: its stored
 * value is enforced on its own, for any XML-RPC sign-in another plugin keeps.
 *
 * @param {Object}  props
 * @param {?string} [props.href] Settings → Site hardening, when known
 */
export const XmlrpcOverrideNote = ( { href } ) => (
	<Note>
		<span>
			{ __(
				'XML-RPC is turned off in Site hardening. This setting still applies to any XML-RPC sign-in another plugin keeps available.'
			) }{ ' ' }
			{ href && <a href={ href }>{ __( 'Open Site hardening' ) }</a> }
		</span>
	</Note>
);
