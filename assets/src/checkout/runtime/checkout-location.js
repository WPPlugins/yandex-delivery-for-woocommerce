import { loadYandexMaps } from '../../point-picker/map/yandex-maps.js';

const MOSCOW = Object.freeze({ latitude: 55.75, longitude: 37.625 });
const valid = (point) => Number.isFinite(point?.latitude) && Math.abs(point.latitude) <= 90
  && Number.isFinite(point?.longitude) && Math.abs(point.longitude) <= 180;

const bounded = (operation, timeoutMs) => new Promise((resolve, reject) => {
  const timer = setTimeout(() => reject(new Error('location_timeout')), timeoutMs);
  Promise.resolve().then(operation).then(resolve, reject).finally(() => clearTimeout(timer));
});

export const resolveMapLocation = async ({ geolocate, geocode, address }) => {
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

const browserMapLocation = (address, apiKey, documentRef) => resolveMapLocation({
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

// Reopening the map can request the same address before geocoding finishes.
const locations = new WeakMap();

export const checkoutLocation = (address, apiKey, documentRef) => {
  const cached = locations.get(documentRef);
  if (cached && cached.address === address && cached.apiKey === apiKey && Date.now() < cached.expiresAt) {
    return cached.promise;
  }
  const promise = browserMapLocation(address, apiKey, documentRef);
  locations.set(documentRef, { address, apiKey, promise, expiresAt: Date.now() + locationMaxAgeMs });
  return promise;
};
