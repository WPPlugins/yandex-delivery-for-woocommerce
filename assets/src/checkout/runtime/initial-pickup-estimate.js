import { loadYandexMaps } from '../../point-picker/map/yandex-maps.js';

const MOSCOW = Object.freeze({ latitude: 55.75, longitude: 37.625 });
const valid = (point) => Number.isFinite(point?.latitude) && Math.abs(point.latitude) <= 90
  && Number.isFinite(point?.longitude) && Math.abs(point.longitude) <= 180;

const bounded = (operation, timeoutMs) => new Promise((resolve, reject) => {
  const timer = setTimeout(() => reject(new Error('location_timeout')), timeoutMs);
  Promise.resolve().then(operation).then(resolve, reject).finally(() => clearTimeout(timer));
});

/** No location failure blocks checkout; neither an estimate nor a point is a selection. */
export const estimateLocation = async ({ geolocate, geocode, address }) => {
  if (typeof address === 'string' && address.trim() !== '') {
    try {
      const point = await bounded(() => geocode(address), 6000);
      if (valid(point)) return point;
    } catch (_error) { /* Continue with browser geolocation. */ }
  }
  try {
    const point = await bounded(geolocate, 4000);
    if (valid(point)) return point;
  } catch (_error) { /* Moscow is the final fallback. */ }
  return MOSCOW;
};

const locationMaxAgeMs = 300000;

const browserEstimateLocation = (address, apiKey, documentRef) => estimateLocation({
  address,
  geolocate: () => new Promise((resolve, reject) => {
    const geolocation = documentRef.defaultView?.navigator?.geolocation;
    if (!geolocation) { reject(new Error('geolocation_unavailable')); return; }
    geolocation.getCurrentPosition(({ coords }) => resolve(coords), reject, {
      enableHighAccuracy: false, maximumAge: locationMaxAgeMs, timeout: 4000,
    });
  }),
  geocode: async (line) => {
    const maps = await loadYandexMaps(apiKey, { documentRef });
    const result = await maps.geocode(line, { results: 1 });
    const coordinates = result?.geoObjects?.get?.(0)?.geometry?.getCoordinates?.();
    return { latitude: coordinates?.[0], longitude: coordinates?.[1] };
  },
});

// The estimate and an open picker can request the same address before geocoding finishes.
const locations = new WeakMap();

export const checkoutLocation = (address, apiKey, documentRef) => {
  const cached = locations.get(documentRef);
  if (cached && cached.address === address && cached.apiKey === apiKey && Date.now() < cached.expiresAt) {
    return cached.promise;
  }
  const promise = browserEstimateLocation(address, apiKey, documentRef);
  locations.set(documentRef, { address, apiKey, promise, expiresAt: Date.now() + locationMaxAgeMs });
  return promise;
};

export const estimateNearbyPickup = async ({ locate, search, quote, isCurrent = () => true }) => {
  const center = await locate();
  if (!isCurrent()) return null;
  const points = await search({
    south: Math.max(-90, center.latitude - 0.15), north: Math.min(90, center.latitude + 0.15),
    west: Math.max(-180, center.longitude - 0.2), east: Math.min(180, center.longitude + 0.2),
  });
  const distance = (point) => (point.lat - center.latitude) ** 2
    + ((point.long - center.longitude) * Math.cos(center.latitude * Math.PI / 180)) ** 2;
  const nearest = [...points].sort((left, right) => distance(left) - distance(right)).slice(0, 3);
  for (const point of nearest) {
    if (!isCurrent()) return null;
    try {
      return await quote(point.id);
    } catch (error) {
      if (error?.superseded || !isCurrent()) return null;
    }
  }
  return null;
};
