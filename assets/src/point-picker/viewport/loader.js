const EMPTY_POINTS = Object.freeze([]);
const BBOX_KEYS = Object.freeze(['south', 'west', 'north', 'east']);
const SETTLED_STATUSES = new Set(['ready', 'empty']);

const INITIAL_STATE = Object.freeze({
    status: 'idle',
    bbox: null,
    points: EMPTY_POINTS,
    error: null,
    retry: null,
});

const isAbortError = (error) => error && (
    error.name === 'AbortError'
    || error.code === 'ABORT_ERR'
);

const pointsFrom = (response) => {
    if (Array.isArray(response)) {
        return response;
    }

    return Array.isArray(response?.points) ? response.points : [];
};

const finiteInRange = (value, minimum, maximum) => (
    typeof value === 'number'
    && Number.isFinite(value)
    && value >= minimum
    && value <= maximum
);

const canonicalBounds = (bbox) => {
    if (!bbox || typeof bbox !== 'object' || Array.isArray(bbox)
        || Object.keys(bbox).length !== BBOX_KEYS.length
        || !BBOX_KEYS.every((key) => Object.prototype.hasOwnProperty.call(bbox, key))
        || !finiteInRange(bbox.south, -90, 90)
        || !finiteInRange(bbox.north, -90, 90)
        || !finiteInRange(bbox.west, -180, 180)
        || !finiteInRange(bbox.east, -180, 180)
        || bbox.south > bbox.north
        || bbox.west > bbox.east) {
        throw new TypeError('bbox must contain one valid bounded viewport');
    }

    return Object.freeze({
        south: bbox.south,
        west: bbox.west,
        north: bbox.north,
        east: bbox.east,
    });
};

const sameBounds = (left, right) => left !== null && right !== null
    && BBOX_KEYS.every((key) => left[key] === right[key]);

/**
 * Loads pickup points for a map viewport. A newer viewport always supersedes
 * the previous one, including when its request resolves after the newer one.
 */
export function createViewportLoader({ loadPoints, debounceMs = 150 } = {}) {
    if (typeof loadPoints !== 'function') {
        throw new TypeError('loadPoints must be a function');
    }

    let state = INITIAL_STATE;
    let debounceTimer = null;
    let activeController = null;
    let revision = 0;
    const listeners = new Set();

    const publish = (nextState) => {
        state = Object.freeze({
            ...nextState,
            points: Object.freeze([...nextState.points]),
        });
        listeners.forEach((listener) => listener(state));
    };

    const isCurrent = (requestRevision) => requestRevision === revision;

    const abortActive = () => {
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    };

    const request = async (requestRevision, bbox, attempt) => {
        if (!isCurrent(requestRevision)) {
            return;
        }

        const controller = new AbortController();
        activeController = controller;

        try {
            const response = await loadPoints(bbox, { signal: controller.signal });
            if (!isCurrent(requestRevision) || controller.signal.aborted) {
                return;
            }

            const points = pointsFrom(response);
            publish({
                status: points.length === 0 ? 'empty' : 'ready',
                bbox,
                points,
                error: null,
                retry: null,
            });
        } catch (error) {
            if (!isCurrent(requestRevision) || controller.signal.aborted || isAbortError(error)) {
                return;
            }

            if (attempt === 0) {
                let retried = false;
                const retry = () => {
                    if (retried || !isCurrent(requestRevision)) {
                        return;
                    }

                    retried = true;
                    publish({
                        status: 'loading',
                        bbox,
                        points: state.points,
                        error: null,
                        retry: null,
                    });
                    request(requestRevision, bbox, 1);
                };

                publish({
                    status: 'retry',
                    bbox,
                    points: state.points,
                    error: null,
                    retry,
                });
                return;
            }

            publish({
                status: 'error',
                bbox,
                points: state.points,
                error,
                retry: null,
            });
        } finally {
            if (activeController === controller) {
                activeController = null;
            }
        }
    };

    const load = (rawBounds) => {
        const bbox = canonicalBounds(rawBounds);
        if (sameBounds(state.bbox, bbox)
            && (state.status === 'loading' || SETTLED_STATUSES.has(state.status))) {
            return;
        }

        revision += 1;
        const requestRevision = revision;

        if (debounceTimer) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        abortActive();

        publish({
            status: 'loading',
            bbox,
            points: state.points,
            error: null,
            retry: null,
        });

        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            request(requestRevision, bbox, 0);
        }, debounceMs);
    };

    return Object.freeze({
        load,
        cancel() {
            revision += 1;
            if (debounceTimer) {
                clearTimeout(debounceTimer);
                debounceTimer = null;
            }
            abortActive();
            publish({ ...state, status: 'idle', error: null, retry: null });
        },
        getState() {
            return state;
        },
        subscribe(listener) {
            if (typeof listener !== 'function') {
                throw new TypeError('listener must be a function');
            }

            listeners.add(listener);
            return () => listeners.delete(listener);
        },
    });
}
