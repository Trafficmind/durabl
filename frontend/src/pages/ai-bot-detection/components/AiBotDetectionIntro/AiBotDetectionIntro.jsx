import classNames from 'classnames';
import { __ } from 'lib/i18n';

import flowConnectors from 'assets/illustrations/ai-bot-detection/flow-connectors.svg';
import edgeCloud from 'assets/illustrations/ai-bot-detection/edge-cloud.svg';
import visitors from 'assets/illustrations/ai-bot-detection/visitors.svg';
import protectedSite from 'assets/illustrations/ai-bot-detection/protected-site.svg';
import {
	BENEFITS,
	DECISIONS,
	SIGNALS,
	STAGES,
	STEPS,
	Tones,
	VERDICTS,
	iconStroke,
} from './constants';

import styles from './styles.module.css';

const TONE_CLASS = {
	[ Tones.SUCCESS ]: styles.success,
	[ Tones.CAUTION ]: styles.caution,
	[ Tones.CRITICAL ]: styles.critical,
	[ Tones.ACCENT ]: styles.accent,
};

const ChipIcon = ( { Icon, tone } ) => (
	<span className={ classNames( styles.chipIcon, TONE_CLASS[ tone ] ) }>
		<Icon size={ 16 } strokeWidth={ iconStroke( 16 ) } />
	</span>
);

const Chip = ( { item, className } ) => (
	<div className={ classNames( styles.chip, className ) }>
		<ChipIcon Icon={ item.Icon } tone={ item.tone } />
		<span className={ styles.chipLabel }>{ item.label }</span>
	</div>
);

const FlowDiagram = () => (
	<div
		className={ styles.diagram }
		role="img"
		aria-label={ __(
			'Incoming traffic reaches the Trafficmind edge, where it is inspected and scored on behavior, device, TLS and IP signals, then blocked, challenged, rate limited or allowed through to your WordPress site.'
		) }
	>
		<img
			className={ styles.connectors }
			src={ flowConnectors }
			alt=""
			width={ 971 }
			height={ 248 }
		/>
		{ STAGES.map( ( stage ) => (
			<span
				key={ stage.key }
				className={ styles.stage }
				style={ { left: stage.left } }
			>
				{ stage.label }
			</span>
		) ) }
		<img
			className={ styles.visitors }
			src={ visitors }
			alt=""
			width={ 96 }
			height={ 60 }
		/>
		<img
			className={ styles.edgeLogo }
			src={ edgeCloud }
			alt=""
			width={ 86 }
			height={ 49 }
		/>
		<div className={ classNames( styles.column, styles.verdicts ) }>
			{ VERDICTS.map( ( item ) => (
				<Chip key={ item.key } item={ item } />
			) ) }
		</div>
		<div className={ styles.signals }>
			{ SIGNALS.map( ( item ) => (
				<Chip
					key={ item.key }
					item={ { ...item, tone: Tones.ACCENT } }
					className={ styles.signal }
				/>
			) ) }
		</div>
		<div className={ classNames( styles.column, styles.decisions ) }>
			{ DECISIONS.map( ( item ) => (
				<Chip key={ item.key } item={ item } />
			) ) }
		</div>
		<img
			className={ styles.site }
			src={ protectedSite }
			alt=""
			width={ 163 }
			height={ 149 }
		/>
	</div>
);

export const AiBotDetectionIntro = () => (
	<div className={ styles.intro }>
		<section
			className={ styles.card }
			aria-label={ __( 'How AI bot detection works' ) }
		>
			<div className={ styles.titles }>
				<h2 className={ styles.title }>
					{ __( 'How AI Bot Detection works' ) }
				</h2>
				<p className={ styles.subtitle }>
					{ __(
						'Trafficmind evaluates requests at the edge and applies configured actions before traffic reaches WordPress'
					) }
				</p>
			</div>
			<div className={ styles.stageArea }>
				<FlowDiagram />
			</div>
			<ol className={ styles.steps }>
				{ STEPS.map( ( step, index ) => (
					<li key={ step.key } className={ styles.step }>
						<span className={ styles.stepNumber }>
							{ index + 1 }
						</span>
						<span className={ styles.stepBody }>
							<span className={ styles.stepTitle }>
								{ step.title }
							</span>
							<span className={ styles.stepText }>
								{ step.text }
							</span>
						</span>
					</li>
				) ) }
			</ol>
		</section>
		<section
			className={ classNames( styles.card, styles.benefits ) }
			aria-label={ __( 'Key benefits' ) }
		>
			<h2 className={ styles.title }>{ __( 'Key benefits' ) }</h2>
			<ul className={ styles.benefitList }>
				{ BENEFITS.map( ( { key, Icon, box, title, text } ) => (
					<li key={ key } className={ styles.benefit }>
						<span className={ styles.benefitIcon }>
							<Icon
								size={ 20 }
								strokeWidth={ iconStroke( 20, box ) }
							/>
						</span>
						<span className={ styles.benefitBody }>
							<span className={ styles.benefitTitle }>
								{ title }
							</span>
							<span className={ styles.benefitText }>
								{ text }
							</span>
						</span>
					</li>
				) ) }
			</ul>
		</section>
	</div>
);
