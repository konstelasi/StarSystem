/** Said when a module's code failed on something the person did. */
export const ACTION_FAILED =
    'Something went wrong in this page. What you typed is still here.';

/** Whether an error came from something the person did, not from drawing. */
export const fromAnAction = (info: string): boolean =>
    /(watcher callback|event handler)$|#runtime-[356]$/.test(info);
