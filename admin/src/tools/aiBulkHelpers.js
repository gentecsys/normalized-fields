import { __, sprintf } from '@wordpress/i18n';

/** Seconds between progress checks. */
export const POLL_MS = 4000;

/**
 * Whether an answer is a run view (anything else is never rendered).
 *
 * @param {unknown} data Answer of the run routes.
 * @return {boolean} Whether it is a run view.
 */
export const isRunView = ( data ) =>
	typeof data?.id === 'string' &&
	typeof data.status === 'string' &&
	typeof data.progress === 'object' &&
	data.progress !== null;

/**
 * Whether the job has not ended yet (a pause takes effect at its next step).
 *
 * @param {Object} view Run view.
 * @return {boolean} Whether to keep checking.
 */
export const isOpen = ( view ) =>
	!! view && ( view.status === 'queued' || view.status === 'running' );

/**
 * Whether a run is still working: queued or running, and not paused.
 *
 * @param {Object} view Run view.
 * @return {boolean} Whether to keep checking.
 */
export const isWorking = ( view ) =>
	!! view &&
	! view.paused &&
	( view.status === 'queued' || view.status === 'running' );

/**
 * The buttons a run offers: pause while working, resume when it is paused
 * or stopped before the end, undo once it has ended and changed something.
 *
 * @param {Object} view Run view.
 * @return {{pause:boolean,resume:boolean,undo:boolean}} Which buttons to show.
 */
export const actionsFor = ( view ) => {
	const ended = view.status === 'done' || view.status === 'failed';
	return {
		pause: isWorking( view ),
		resume:
			view.paused ||
			( ended && view.stopped.startsWith( 'nfields_ai_' ) ),
		undo: ended && view.can_undo,
	};
};

/**
 * The sentence for the numbers of a run.
 *
 * @param {Object} progress Progress of a run.
 * @return {string} Text.
 */
export const progressText = ( progress ) =>
	sprintf(
		/* translators: 1: posts looked at, 2: posts filled, 3: posts left as they were because every chosen field had a value, 4: posts that failed. */
		__(
			'%1$d posts looked at: %2$d filled, %3$d kept (already had values), %4$d failed.',
			'normalized-fields'
		),
		progress.seen ?? 0,
		progress.filled ?? 0,
		progress.skipped ?? 0,
		progress.failed ?? 0
	);

/**
 * The body a run route takes.
 *
 * @param {Object} form Form state.
 * @return {Object} Request body.
 */
export const runBody = ( form ) => ( {
	post_type: form.postType,
	fields: form.fields,
	template: form.template,
	limit: Number.parseInt( form.limit, 10 ) || 0,
	token_budget: Number.parseInt( form.budget, 10 ) || 0,
	overwrite: !! form.overwrite,
} );

/**
 * Whether the form has what a run needs.
 *
 * @param {Object} form Form state.
 * @return {boolean} Whether it can be sent.
 */
export const canSend = ( form ) =>
	form.postType !== '' &&
	form.fields.length > 0 &&
	form.template.trim() !== '';

/**
 * Add a `{field}` placeholder to a template, after a space when needed.
 *
 * @param {string} template Template.
 * @param {string} name     Field name.
 * @return {string} Template.
 */
export const addPlaceholder = ( template, name ) =>
	`${ template }${ template === '' || /\s$/.test( template ) ? '' : ' ' }{${ name }}`;

/**
 * Show a value from a dry run as text.
 *
 * @param {unknown} value Value.
 * @return {string} Text.
 */
export const valueText = ( value ) =>
	typeof value === 'string' ? value : JSON.stringify( value );
