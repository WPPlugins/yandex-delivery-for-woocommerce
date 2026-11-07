import { PointPickerError } from './errors.js';
import { freezePickupPoint } from './point.js';

const SAFE_ERRORS = Object.freeze({
  invalid_request: Object.freeze({ status: 400, retriable: false }),
  rate_limited: Object.freeze({ status: 429, retriable: true }),
  point_source_failed: Object.freeze({ status: 502, retriable: true }),
  rate_limit_unavailable: Object.freeze({ status: 503, retriable: true }),
});

const finiteInRange = (value, minimum, maximum) =>
  typeof value === 'number' && Number.isFinite(value) && value >= minimum && value <= maximum;

const validateBounds = ({ south, west, north, east }) => {
  if (!finiteInRange(south, -90, 90) || !finiteInRange(north, -90, 90)
    || !finiteInRange(west, -180, 180) || !finiteInRange(east, -180, 180)
    || south > north || west > east) {
    throw new PointPickerError('invalid_search_bounds');
  }
};

const parseSafeError = (status, payload) => {
  const error = payload && typeof payload === 'object' && !Array.isArray(payload)
    && Object.keys(payload).length === 2
    && payload.schema_version === 1
    && payload.error;
  const mapped = error && SAFE_ERRORS[error.code];
  if (!mapped || typeof error !== 'object' || Array.isArray(error)
    || Object.keys(error).length !== 2
    || mapped.status !== status || mapped.retriable !== error.retriable) {
    throw new PointPickerError('invalid_response');
  }

  throw new PointPickerError(error.code, { retriable: mapped.retriable });
};

const jsonPayload = async (response) => {
  try {
    return await response.json();
  } catch (error) {
    if (error && error.name === 'AbortError') {
      throw error;
    }
    throw new PointPickerError('invalid_response');
  }
};

const nonEmptyString = (value) => typeof value === 'string' && value.trim() !== '';

const checkoutHeaders = (auth) => {
  if (!auth || typeof auth !== 'object' || !nonEmptyString(auth.nonce)) {
    throw new PointPickerError('invalid_endpoint');
  }
  if (auth.channel === 'classic' && Object.keys(auth).every((key) => ['channel', 'nonce'].includes(key))) {
    return { 'X-WP-Nonce': auth.nonce };
  }
  if (auth.channel === 'store-api'
    && Object.keys(auth).every((key) => ['channel', 'nonce', 'wpNonce', 'cartToken'].includes(key))
    && nonEmptyString(auth.wpNonce)
    && (auth.cartToken === undefined || nonEmptyString(auth.cartToken))) {
    return {
      Nonce: auth.nonce,
      'X-WP-Nonce': auth.wpNonce,
      ...(auth.cartToken === undefined ? {} : { 'Cart-Token': auth.cartToken }),
    };
  }
  throw new PointPickerError('invalid_endpoint');
};

/**
 * A checkout-bound read source. It has no retry, debounce, or route knowledge.
 */
export const createPickupPointRestSource = (endpoint, {
  fetchImpl = globalThis.fetch,
  origin = globalThis.location && globalThis.location.origin,
  groupIdentity,
  checkoutAuth,
} = {}) => {
  if (typeof endpoint !== 'string' || endpoint.trim() === '' || typeof fetchImpl !== 'function' || typeof origin !== 'string' || origin === '') {
    throw new PointPickerError('invalid_endpoint');
  }
  if (typeof groupIdentity !== 'string' || !/^v1:[a-f0-9]{64}$/.test(groupIdentity)) {
    throw new PointPickerError('invalid_endpoint');
  }
  const authHeaders = checkoutHeaders(checkoutAuth);

  let url;
  try {
    url = new URL(endpoint, origin);
  } catch (_error) {
    throw new PointPickerError('invalid_endpoint');
  }
  if (url.origin !== origin) {
    throw new PointPickerError('invalid_endpoint');
  }

  return Object.freeze({
    async search(bounds, { signal } = {}) {
      validateBounds(bounds);
      const payload = {
        schema_version: 1,
        bbox: {
          latitude: { from: bounds.south, to: bounds.north },
          longitude: { from: bounds.west, to: bounds.east },
        },
        group_identity: groupIdentity,
      };

      let response;
      try {
        response = await fetchImpl(url.toString(), {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...authHeaders },
          credentials: 'same-origin',
          body: JSON.stringify(payload),
          signal,
        });
      } catch (error) {
        if (error && error.name === 'AbortError') {
          throw error;
        }
        throw new PointPickerError('point_source_failed', { retriable: true });
      }

      const responsePayload = await jsonPayload(response);
      if (!response.ok) {
        return parseSafeError(response.status, responsePayload);
      }
      if (!responsePayload || typeof responsePayload !== 'object' || Array.isArray(responsePayload)
        || Object.keys(responsePayload).length !== 2
        || responsePayload.schema_version !== 1
        || !Array.isArray(responsePayload.pickup_points)) {
        throw new PointPickerError('invalid_response');
      }

      const points = responsePayload.pickup_points.map((point) => freezePickupPoint(point, 'invalid_response'));
      if (new Set(points.map((point) => point.id)).size !== points.length) {
        throw new PointPickerError('invalid_response');
      }

      return Object.freeze(points);
    },
  });
};
