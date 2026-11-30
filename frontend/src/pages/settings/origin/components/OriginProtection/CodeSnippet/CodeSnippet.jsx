import { __ } from 'lib/i18n';
import { CircleCheckIcon, FilesIcon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import {
	keepWordsUnselected,
	rowClickHandler,
} from '../../../../../../lib/rowClick';
import { useCopySnippet } from './hooks/useCopySnippet';
import styles from './styles.module.css';

// One block of config or shell text with its copy button, each line numbered
// (Figma 11292:96830). `label` names where it goes (a file path) and is printed
// as data, not as a sentence. `copyText` is for an illustrative block: the
// button copies that part only, since the block as shown is not meant to be
// pasted whole. The numbers are drawn beside the lines, never copied.
export const CodeSnippet = ( { code, label, copyText } ) => {
	const { copied, copy } = useCopySnippet( copyText ?? code );

	return (
		<div
			className={ styles.snippet }
			onClick={ rowClickHandler( copy ) }
			onMouseDown={ keepWordsUnselected }
		>
			<div className={ styles.head }>
				<TruncatedLabel
					bare
					className={ styles.label }
					text={ label }
				/>
				<button
					type="button"
					className={ styles.copy }
					onClick={ copy }
					aria-label={ __( 'Copy to clipboard' ) }
				>
					{ copied ? (
						<CircleCheckIcon size={ 20 } />
					) : (
						<FilesIcon size={ 20 } />
					) }
				</button>
			</div>
			<div className={ styles.code }>
				{ code
					.replace( /\n$/, '' )
					.split( '\n' )
					.map( ( line, index ) => (
						<div key={ index } className={ styles.line }>
							<span
								className={ styles.number }
								aria-hidden="true"
							>
								{ index + 1 }
							</span>
							<code className={ styles.text }>{ line }</code>
						</div>
					) ) }
			</div>
		</div>
	);
};
