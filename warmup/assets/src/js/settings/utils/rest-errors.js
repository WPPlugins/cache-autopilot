export const isRefreshInProgressError = (err) => (
    err?.code === "refresh_in_progress"
    || err?.data?.status === 409
);
