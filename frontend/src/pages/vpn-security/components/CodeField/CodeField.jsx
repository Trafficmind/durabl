import classNames from 'classnames';

import { __ } from 'lib/i18n';
import { LockLucideIcon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';

import { CopyField } from './CopyField';
import styles from './styles.module.css';

// The mockup's 20px glyphs are stroked at 1.2px: 1.44 in lucide's 24-unit box.
const GLYPH_STROKE = 1.44;

/**
 * The 44px field a promo code sits in (Figma "Fields").
 *
 * @param {Object}                 props
 * @param {'hidden'|'code'|'note'} props.variant `hidden` — dashed, locked; `code` —
 *                                               the code, the whole field copying it;
 *                                               `note` — a greyed line in
 *                                               place of the code
 * @param {string}                 [props.text]  the code, or the note
 */
export const CodeField = ( { variant, text } ) => {
	if ( 'code' === variant ) {
		return <CopyField text={ text } />;
	}

	return (
		<div className={ classNames( styles.field, styles[ variant ] ) }>
			{ 'hidden' === variant && (
				<LockLucideIcon
					size={ 20 }
					strokeWidth={ GLYPH_STROKE }
					className={ styles.glyph }
				/>
			) }
			<TruncatedLabel
				bare
				className={ styles.text }
				text={ 'hidden' === variant ? __( 'Promo code hidden' ) : text }
			/>
		</div>
	);
};
