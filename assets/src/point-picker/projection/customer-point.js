import { __, _x, sprintf } from '../../i18n.js';

const KNOWN_OPERATORS = Object.freeze({
  market_l4g: 'market',
  '5post': '5post',
});

const notSpecified = () => __('Not specified', 'yandex-delivery-for-woocommerce');

export const pointTypeLabel = (type) => {
  if (type === 'pickup_point') return _x('Pickup point', 'pickup point type', 'yandex-delivery-for-woocommerce');
  if (type === 'terminal') return _x('Terminal', 'pickup point type', 'yandex-delivery-for-woocommerce');
  return _x('Other', 'pickup point type', 'yandex-delivery-for-woocommerce');
};

export const operatorLabel = (operatorId) => {
  if (KNOWN_OPERATORS[operatorId] === 'market') {
    return __('Yandex Market and partners', 'yandex-delivery-for-woocommerce');
  }
  if (KNOWN_OPERATORS[operatorId] === '5post') return '5Post';
  return __('Other operator', 'yandex-delivery-for-woocommerce');
};

/** Static filter vocabulary: current viewport contents never redefine user choices. */
export const customerPointFilters = () => Object.freeze([
  Object.freeze({
    id: 'type:pickup_point',
    group: 'type',
    groupLabel: __('Type', 'yandex-delivery-for-woocommerce'),
    shortLabel: pointTypeLabel('pickup_point'),
    /* translators: %s: human-readable pickup point type. */
    label: sprintf(__('Type: %s', 'yandex-delivery-for-woocommerce'), pointTypeLabel('pickup_point')),
    matches: (point) => point.type === 'pickup_point',
  }),
  Object.freeze({
    id: 'type:terminal',
    group: 'type',
    groupLabel: __('Type', 'yandex-delivery-for-woocommerce'),
    shortLabel: pointTypeLabel('terminal'),
    /* translators: %s: human-readable pickup point type. */
    label: sprintf(__('Type: %s', 'yandex-delivery-for-woocommerce'), pointTypeLabel('terminal')),
    matches: (point) => point.type === 'terminal',
  }),
  Object.freeze({
    id: 'operator:market_l4g',
    group: 'operator',
    groupLabel: __('Operator', 'yandex-delivery-for-woocommerce'),
    shortLabel: operatorLabel('market_l4g'),
    /* translators: %s: customer-facing pickup point operator. */
    label: sprintf(__('Operator: %s', 'yandex-delivery-for-woocommerce'), operatorLabel('market_l4g')),
    matches: (point) => point.operator_id === 'market_l4g',
  }),
  Object.freeze({
    id: 'operator:5post',
    group: 'operator',
    groupLabel: __('Operator', 'yandex-delivery-for-woocommerce'),
    shortLabel: operatorLabel('5post'),
    /* translators: %s: customer-facing pickup point operator. */
    label: sprintf(__('Operator: %s', 'yandex-delivery-for-woocommerce'), operatorLabel('5post')),
    matches: (point) => point.operator_id === '5post',
  }),
  Object.freeze({
    id: 'operator:other',
    group: 'operator',
    groupLabel: __('Operator', 'yandex-delivery-for-woocommerce'),
    shortLabel: operatorLabel(null),
    /* translators: %s: customer-facing pickup point operator. */
    label: sprintf(__('Operator: %s', 'yandex-delivery-for-woocommerce'), operatorLabel(null)),
    matches: (point) => !Object.prototype.hasOwnProperty.call(KNOWN_OPERATORS, point.operator_id),
  }),
  Object.freeze({
    id: 'service:fitting',
    group: null,
    shortLabel: __('Fitting available', 'yandex-delivery-for-woocommerce'),
    label: __('Fitting available', 'yandex-delivery-for-woocommerce'),
    matches: (point) => point.services?.fitting_allowed === true,
  }),
]);

const dateParts = (now, offsetHours) => {
  const local = new Date(now.getTime() + (offsetHours * 60 * 60 * 1000));
  return {
    day: local.getUTCDay() === 0 ? 7 : local.getUTCDay(),
    minutes: (local.getUTCHours() * 60) + local.getUTCMinutes(),
    date: local.toISOString().slice(0, 10),
  };
};

const timeText = (minutes) => `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
const restrictionFor = (restrictions, day) => restrictions.find((restriction) => restriction.days.includes(day));
const completeRestriction = (restriction) => restriction
  && Number.isSafeInteger(restriction.time_from_minutes)
  && Number.isSafeInteger(restriction.time_to_minutes);

const dayOffDates = (dayoffs) => {
  const dates = new Set();
  for (const dayoff of dayoffs) {
    const date = new Date(dayoff.timestamp * 1000);
    const declared = new Date(dayoff.date_utc);
    if (Number.isNaN(date.getTime()) || Number.isNaN(declared.getTime())
      || date.toISOString().slice(0, 10) !== declared.toISOString().slice(0, 10)) return null;
    dates.add(date.toISOString().slice(0, 10));
  }
  return dates;
};

export const projectSchedule = (point, now = new Date()) => {
  const schedule = point?.schedule;
  if (!(now instanceof Date) || Number.isNaN(now.getTime())
    || !schedule || !Number.isSafeInteger(schedule.time_zone_offset_hours)
    || schedule.time_zone_offset_hours < -24 || schedule.time_zone_offset_hours > 24
    || !Array.isArray(schedule.restrictions) || !Array.isArray(point?.dayoffs)) {
    return Object.freeze({ hours: notSpecified(), status: notSpecified() });
  }
  const local = dateParts(now, schedule.time_zone_offset_hours);
  const declaredDayOffs = dayOffDates(point.dayoffs);
  if (declaredDayOffs === null) {
    return Object.freeze({ hours: notSpecified(), status: notSpecified() });
  }
  if (declaredDayOffs.has(local.date)) {
    return Object.freeze({
      hours: __('Closed today', 'yandex-delivery-for-woocommerce'),
      status: __('Closed now', 'yandex-delivery-for-woocommerce'),
    });
  }

  const today = restrictionFor(schedule.restrictions, local.day);
  const previousDay = local.day === 1 ? 7 : local.day - 1;
  const previous = restrictionFor(schedule.restrictions, previousDay);
  const active = completeRestriction(today) && today.time_from_minutes <= today.time_to_minutes
    ? local.minutes >= today.time_from_minutes && local.minutes < today.time_to_minutes
    : completeRestriction(today) && today.time_from_minutes > today.time_to_minutes
      ? local.minutes >= today.time_from_minutes
      : false;
  const activeFromPrevious = completeRestriction(previous)
    && previous.time_from_minutes > previous.time_to_minutes
    && local.minutes < previous.time_to_minutes;
  const displayed = activeFromPrevious ? previous : today;
  if (!completeRestriction(displayed)) {
    return Object.freeze({ hours: notSpecified(), status: notSpecified() });
  }

  return Object.freeze({
    hours: `${timeText(displayed.time_from_minutes)}–${timeText(displayed.time_to_minutes)}`,
    status: active || activeFromPrevious
      ? __('Open now', 'yandex-delivery-for-woocommerce')
      : __('Closed now', 'yandex-delivery-for-woocommerce'),
  });
};

const yesNoUnknown = (value) => {
  if (value === true) return __('Yes', 'yandex-delivery-for-woocommerce');
  if (value === false) return __('No', 'yandex-delivery-for-woocommerce');
  return notSpecified();
};

const servicesText = (services) => {
  if (!services) return notSpecified();
  return [
    /* translators: %s: yes, no, or not specified. */
    sprintf(__('Fitting: %s', 'yandex-delivery-for-woocommerce'), yesNoUnknown(services.fitting_allowed)),
    /* translators: %s: yes, no, or not specified. */
    sprintf(__('Partial refusal: %s', 'yandex-delivery-for-woocommerce'), yesNoUnknown(services.partial_refuse_allowed)),
    /* translators: %s: yes, no, or not specified. */
    sprintf(__('Package opening: %s', 'yandex-delivery-for-woocommerce'), yesNoUnknown(services.unboxing_allowed)),
  ].join('; ');
};

/** Minimal customer-only summary: no provider IDs, contacts, instructions, price, or ETA. */
export const projectCustomerPointSummary = (point) => {
  const title = String(point?.name ?? point?.title ?? __('Pickup point', 'yandex-delivery-for-woocommerce'));
  const type = pointTypeLabel(point?.type);
  return Object.freeze({
    title,
    address: String(point?.full_address ?? point?.address ?? ''),
    type,
    /* translators: %s: selected pickup point name. */
    ariaLabel: sprintf(__('Selected: %s', 'yandex-delivery-for-woocommerce'), title),
  });
};

/** Closed, customer-only card projection: no provider IDs, contacts, instructions, price, or ETA. */
export const projectCustomerPointCard = (point, now = new Date()) => {
  const summary = projectCustomerPointSummary(point);
  const customerSummary = {
    title: summary.title,
    address: summary.address,
    ariaLabel: summary.ariaLabel,
  };
  const schedule = projectSchedule(point, now);
  return Object.freeze({
    ...customerSummary,
    details: Object.freeze([
      Object.freeze({ label: __('Operator', 'yandex-delivery-for-woocommerce'), value: operatorLabel(point?.operator_id) }),
      Object.freeze({ label: __('Type', 'yandex-delivery-for-woocommerce'), value: pointTypeLabel(point?.type) }),
      Object.freeze({ label: __('Opening hours', 'yandex-delivery-for-woocommerce'), value: schedule.hours }),
      Object.freeze({ label: __('Status', 'yandex-delivery-for-woocommerce'), value: schedule.status }),
      Object.freeze({ label: __('Services', 'yandex-delivery-for-woocommerce'), value: servicesText(point?.services) }),
    ]),
  });
};
