import { PointPickerError } from './errors.js';

const POINT_KEYS = Object.freeze([
  'id',
  'name',
  'full_address',
  'lat',
  'long',
  'type',
  'payment_methods',
  'available_for_dropoff',
  'operator_id',
  'schedule',
  'dayoffs',
  'services',
]);
const SCHEDULE_KEYS = Object.freeze(['time_zone_offset_hours', 'restrictions']);
const RESTRICTION_KEYS = Object.freeze(['days', 'time_from_minutes', 'time_to_minutes']);
const DAY_OFF_KEYS = Object.freeze(['timestamp', 'date_utc']);
const SERVICE_KEYS = Object.freeze(['fitting_allowed', 'partial_refuse_allowed', 'unboxing_allowed']);
const pointTypes = new Set(['pickup_point', 'terminal']);

const record = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
const exactKeys = (value, keys) => record(value)
  && Object.keys(value).length === keys.length
  && keys.every((key) => Object.prototype.hasOwnProperty.call(value, key));
const nonEmptyString = (value) => typeof value === 'string' && value.trim() !== '';
const finiteInRange = (value, minimum, maximum) =>
  typeof value === 'number' && Number.isFinite(value) && value >= minimum && value <= maximum;
const nullableBoolean = (value) => value === null || typeof value === 'boolean';
const nullableMinute = (value) => value === null
  || (Number.isSafeInteger(value) && value >= 0 && value <= 1439);

const invalid = (code) => {
  throw new PointPickerError(code);
};

const freezeSchedule = (schedule, code) => {
  if (schedule === null) return null;
  if (!exactKeys(schedule, SCHEDULE_KEYS)
    || (schedule.time_zone_offset_hours !== null
      && !Number.isSafeInteger(schedule.time_zone_offset_hours))
    || !Array.isArray(schedule.restrictions)) return invalid(code);

  const restrictions = schedule.restrictions.map((restriction) => {
    if (!exactKeys(restriction, RESTRICTION_KEYS)
      || !Array.isArray(restriction.days)
      || !restriction.days.every((day) => Number.isSafeInteger(day) && day >= 1 && day <= 7)
      || new Set(restriction.days).size !== restriction.days.length
      || !nullableMinute(restriction.time_from_minutes)
      || !nullableMinute(restriction.time_to_minutes)) return invalid(code);
    return Object.freeze({
      days: Object.freeze([...restriction.days]),
      time_from_minutes: restriction.time_from_minutes,
      time_to_minutes: restriction.time_to_minutes,
    });
  });

  return Object.freeze({
    time_zone_offset_hours: schedule.time_zone_offset_hours,
    restrictions: Object.freeze(restrictions),
  });
};

const freezeDayOffs = (dayoffs, code) => {
  if (!Array.isArray(dayoffs)) return invalid(code);
  return Object.freeze(dayoffs.map((dayoff) => {
    if (!exactKeys(dayoff, DAY_OFF_KEYS)
      || !Number.isSafeInteger(dayoff.timestamp)
      || dayoff.timestamp < 0
      || !nonEmptyString(dayoff.date_utc)) return invalid(code);
    return Object.freeze({ timestamp: dayoff.timestamp, date_utc: dayoff.date_utc });
  }));
};

const freezeServices = (services, code) => {
  if (services === null) return null;
  if (!exactKeys(services, SERVICE_KEYS)
    || !SERVICE_KEYS.every((key) => nullableBoolean(services[key]))) return invalid(code);
  return Object.freeze({
    fitting_allowed: services.fitting_allowed,
    partial_refuse_allowed: services.partial_refuse_allowed,
    unboxing_allowed: services.unboxing_allowed,
  });
};

/** Decode the one exact browser-safe pickup-point shape and freeze it deeply. */
export const freezePickupPoint = (point, errorCode = 'invalid_point') => {
  if (!exactKeys(point, POINT_KEYS)
    || !nonEmptyString(point.id)
    || !nonEmptyString(point.name)
    || !nonEmptyString(point.full_address)
    || !finiteInRange(point.lat, -90, 90)
    || !finiteInRange(point.long, -180, 180)
    || !pointTypes.has(point.type)
    || !Array.isArray(point.payment_methods)
    || !point.payment_methods.every(nonEmptyString)
    || typeof point.available_for_dropoff !== 'boolean'
    || (point.operator_id !== null && !nonEmptyString(point.operator_id))) return invalid(errorCode);

  return Object.freeze({
    id: point.id,
    name: point.name,
    full_address: point.full_address,
    lat: point.lat,
    long: point.long,
    type: point.type,
    payment_methods: Object.freeze([...point.payment_methods]),
    available_for_dropoff: point.available_for_dropoff,
    operator_id: point.operator_id,
    schedule: freezeSchedule(point.schedule, errorCode),
    dayoffs: freezeDayOffs(point.dayoffs, errorCode),
    services: freezeServices(point.services, errorCode),
  });
};
