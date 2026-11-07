export class PointPickerError extends Error {
  constructor(code, { retriable = false } = {}) {
    super(code);
    this.name = 'PointPickerError';
    this.code = code;
    this.retriable = retriable;
  }
}

export const safeError = (error) => {
  if (error instanceof PointPickerError) {
    return Object.freeze({ code: error.code, retriable: error.retriable });
  }

  return Object.freeze({ code: 'point_source_failed', retriable: true });
};
