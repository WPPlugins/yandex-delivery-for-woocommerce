/** Monotonic, reload-safe request revisions for last-current-response wins. */
export const createMutationRevisionTracker = (now = () => Date.now()) => {
	if (typeof now !== 'function') throw new TypeError('A mutation revision clock is required.');
	let latest = 0;
	return Object.freeze({
		begin() {
			const milliseconds = Number(now());
			const candidate = Math.trunc(milliseconds * 1000);
			if (!Number.isSafeInteger(candidate) || candidate < 1) {
				throw new TypeError('The mutation revision clock is invalid.');
			}
			latest = candidate > latest ? candidate : latest + 1;
			return latest;
		},
		isCurrent: (revision) => revision === latest,
	});
};

export const supersededMutation = () => {
	const error = new Error('checkout_selection_superseded');
	error.code = 'checkout_selection_superseded';
	error.superseded = true;
	return error;
};

/** Runs concurrent mutations while exposing a result only for the latest request. */
export const createLatestMutationRunner = (now = () => Date.now()) => {
	const revisions = createMutationRevisionTracker(now);
	return Object.freeze({
		async run(operation) {
			if (typeof operation !== 'function') throw new TypeError('A mutation operation is required.');
			const revision = revisions.begin();
			try {
				const value = await operation(revision);
				if (!revisions.isCurrent(revision)) throw supersededMutation();
				return Object.freeze({ revision, value });
			} catch (error) {
				if (!revisions.isCurrent(revision)) throw supersededMutation();
				throw error;
			}
		},
	});
};
