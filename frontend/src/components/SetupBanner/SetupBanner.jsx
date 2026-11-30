import classNames from 'classnames';
import { forwardRef } from '@wordpress/element';
import { CheckPassedIcon } from 'assets/icons';
import trafficmindCloud from 'assets/brand/TrafficmindCloud.svg';
import styles from './styles.module.css';

// Where the steps stack into a column, one under the other.
const STACK = {
	viewport: styles.byViewport,
	card: styles.byCard,
	wideCard: styles.byWideCard,
};

/**
 * The setup banner (Settings design, Figma 11025:271812): a white card in an
 * accent border with the Trafficmind cloud, a title and a description, and the
 * setup steps as a stepper — a numbered marker per step (a check once it is
 * done, the current one in accent) and a rule filling the room between one
 * step and the next. Settings → General's activation banner and SSL/TLS's
 * certificate offer.
 *
 * The cloud is Trafficmind's in colour: the banner is about Trafficmind's
 * protection, and `logoMiniUrl` is Durabl's white mark for dark surfaces,
 * invisible on this tile.
 *
 * Step labels never wrap. With an `action`, the steps therefore never shrink
 * below their labels, and the action wraps under the steps, right-aligned,
 * once both no longer share a row, instead of covering the last step.
 *
 * Pure render: the caller works out the steps and what they do. The ref is
 * forwarded to the `<section>` (what `hooks/useScrollToHash` scrolls to).
 *
 * @param {Object}        props
 * @param {Node}          props.title             the call to action
 * @param {Node}          props.description       the line under it
 * @param {Array<Object>} props.steps             the steps in order, each
 *                                                `{ key, label, done?, current?,
 *                                                onClick? }`; a step with
 *                                                `onClick` draws its label as an
 *                                                accent text button calling it
 *                                                (Settings: the current step's
 *                                                label is its action)
 * @param {Node}          [props.details]         more lines under the description
 *                                                (why a step needs attention, a
 *                                                link)
 * @param {Node}          [props.action]          a control at the end of the
 *                                                steps' row (SSL/TLS: a `Button`
 *                                                to the current step)
 * @param {boolean}       [props.accentDoneRules] draws the rule after a done step
 *                                                in accent, so the rules show the
 *                                                progress
 * @param {string}        [props.stackBy]         when the steps stack into a
 *                                                column: 'viewport' (default) at
 *                                                wp-admin's mobile breakpoint
 *                                                (782px), which also aligns the
 *                                                cloud with the title's first
 *                                                line; 'card' once the card's
 *                                                content is narrower than 720px,
 *                                                the action then stretched under
 *                                                the steps; 'wideCard' once it
 *                                                is narrower than 1140px, for a
 *                                                row of four steps (Settings'
 *                                                activation banner)
 * @param {string}        [props.id]              the section's id (a landing
 *                                                target)
 * @param {string}        [props.ariaLabel]       names the section as a region
 * @param {string}        [props.className]       the caller's class on the
 *                                                section, for a property the
 *                                                banner does not set (such as
 *                                                `scroll-margin-top`)
 * @param {Node}          [props.children]        rendered inside the section
 *                                                after the steps (the banner's
 *                                                own dialogs). With
 *                                                `stackBy="card"` or `"wideCard"`
 *                                                the section is
 *                                                a size container, which also
 *                                                holds fixed-position content,
 *                                                so a dialog's backdrop would be
 *                                                pinned to the banner: keep
 *                                                dialogs out of a `card` banner
 */
export const SetupBanner = forwardRef( function SetupBanner(
	{
		title,
		description,
		steps,
		details,
		action,
		accentDoneRules = false,
		stackBy = 'viewport',
		id,
		ariaLabel,
		className,
		children,
	},
	ref
) {
	const list = (
		<ol className={ styles.steps }>
			{ steps.map( ( step, index ) => (
				<li
					key={ step.key }
					className={ classNames(
						styles.step,
						step.done && styles.done,
						step.current && styles.current
					) }
				>
					<span className={ styles.marker } aria-hidden="true">
						{ step.done ? (
							<CheckPassedIcon size={ 12 } strokeWidth={ 2 } />
						) : (
							index + 1
						) }
					</span>
					{ step.onClick ? (
						<button
							type="button"
							className={ styles.stepAction }
							onClick={ step.onClick }
						>
							{ step.label }
						</button>
					) : (
						<span className={ styles.stepLabel }>
							{ step.label }
						</span>
					) }
				</li>
			) ) }
		</ol>
	);

	return (
		<section
			id={ id }
			ref={ ref }
			aria-label={ ariaLabel }
			className={ classNames(
				styles.banner,
				STACK[ stackBy ] ?? STACK.viewport,
				accentDoneRules && styles.accentDoneRules,
				className
			) }
		>
			<div className={ styles.head }>
				<span className={ styles.logo } aria-hidden="true">
					<img src={ trafficmindCloud } alt="" width={ 32 } />
				</span>
				<div className={ styles.text }>
					<span className={ styles.title }>{ title }</span>
					<span className={ styles.description }>
						{ description }
					</span>
					{ details }
				</div>
			</div>
			{ action ? (
				<div className={ styles.footer }>
					{ list }
					{ action }
				</div>
			) : (
				list
			) }
			{ children }
		</section>
	);
} );
