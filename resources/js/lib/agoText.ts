/**
 * How long ago something happened, in the largest unit that still says
 * enough.
 */
export function agoText(minutes: number): string {
    if (minutes < 1) {
        return 'less than a minute ago';
    }

    if (minutes < 120) {
        return minutes === 1 ? '1 minute ago' : `${minutes} minutes ago`;
    }

    if (minutes < 2880) {
        return `${Math.floor(minutes / 60)} hours ago`;
    }

    return `${Math.floor(minutes / 1440)} days ago`;
}
