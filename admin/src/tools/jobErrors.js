import { __ } from '@wordpress/i18n';

/** Errors a job ends with, by code. Any other error is a message of its own. */
export const JOB_ERRORS = {
	acf_unavailable: __(
		'ACF was switched off while the job ran.',
		'normalized-fields'
	),
	no_group: __(
		'The field group is gone, or it cannot be ported any more.',
		'normalized-fields'
	),
};
