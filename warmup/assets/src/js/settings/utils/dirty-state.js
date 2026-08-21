export const hasDirtyOptions = (options, originalOptions) => (
    JSON.stringify(options) !== JSON.stringify(originalOptions)
);
