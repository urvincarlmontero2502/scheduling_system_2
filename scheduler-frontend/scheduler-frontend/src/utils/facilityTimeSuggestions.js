import { getBookingResourceIds } from "./bookingResources.js";
import { dateTimeToMinutes } from "./resourcePricing.js";

const DAY_MINUTES = 24 * 60;
const MAX_SUGGESTIONS = 5;

function isApprovedStatus(status) {
  const value = String(status || "").toLowerCase();
  return (
    value.includes("approv") ||
    value.includes("accept") ||
    value.includes("confirm") ||
    value === "yes"
  );
}

function toSuggestionDateTime(minutes) {
  return new Date(minutes * 60000).toISOString().replace("T", " ").slice(0, 19);
}

export function getFacilityTimeSuggestions({
  bookings = [],
  facilities = [],
  conflict,
  conflictFacility,
  startDate,
  endDate,
  startTime,
  endTime,
}) {
  const requestedStart = dateTimeToMinutes(startDate, startTime);
  const requestedEnd = dateTimeToMinutes(endDate, endTime, true);
  if (
    !facilities.length ||
    requestedStart === null ||
    requestedEnd === null ||
    requestedEnd <= requestedStart
  ) {
    return [];
  }

  const duration = requestedEnd - requestedStart;
  const busyIntervals = [];

  for (const booking of bookings) {
    if (!isApprovedStatus(booking.status)) continue;

    const bookingResourceIds = getBookingResourceIds(booking);
    const matchingFacilities = facilities.filter((facility) =>
      bookingResourceIds.includes(
        String(facility.resource_id || facility.id),
      ),
    );
    if (!matchingFacilities.length) continue;

    const bookingStart = dateTimeToMinutes(booking.start_date, booking.start_time);
    const bookingEnd = dateTimeToMinutes(
      booking.end_date || booking.start_date,
      booking.end_time,
      true,
    );
    if (bookingStart === null || bookingEnd === null) return [];

    for (const facility of matchingFacilities) {
      const configuredBuffer = Number(facility.buffer_minutes ?? 30);
      const bufferMinutes = Number.isFinite(configuredBuffer)
        ? Math.max(0, configuredBuffer)
        : 30;
      busyIntervals.push([
        bookingStart - bufferMinutes,
        bookingEnd + bufferMinutes,
      ]);
    }
  }

  busyIntervals.sort((left, right) => left[0] - right[0]);
  const isAvailable = (start) =>
    !busyIntervals.some(
      ([busyStart, busyEnd]) =>
        start < busyEnd && start + duration > busyStart,
    );
  const suggestions = [];
  const addSuggestion = (start, label) => {
    suggestions.push({
      start_time: toSuggestionDateTime(start),
      end_time: toSuggestionDateTime(start + duration),
      label,
    });
  };

  const conflictEnd = dateTimeToMinutes(
    conflict?.end_date || conflict?.start_date,
    conflict?.end_time,
    true,
  );
  const configuredConflictBuffer = Number(
    conflictFacility?.buffer_minutes ?? facilities[0].buffer_minutes ?? 30,
  );
  const conflictBuffer = Number.isFinite(configuredConflictBuffer)
    ? Math.max(0, configuredConflictBuffer)
    : 30;
  const requestedDayEnd =
    Math.floor(requestedStart / DAY_MINUTES) * DAY_MINUTES + DAY_MINUTES;
  let sameDayStart =
    conflictEnd === null
      ? Number.NaN
      : Math.max(requestedStart, conflictEnd + conflictBuffer);

  while (sameDayStart + duration <= requestedDayEnd) {
    if (isAvailable(sameDayStart)) {
      addSuggestion(sameDayStart, "Same date, later time");
      break;
    }
    const overlappingInterval = busyIntervals.find(
      ([busyStart, busyEnd]) =>
        sameDayStart < busyEnd && sameDayStart + duration > busyStart,
    );
    if (!overlappingInterval) break;
    sameDayStart = Math.max(sameDayStart + 1, overlappingInterval[1]);
  }

  for (
    let dayOffset = 1;
    dayOffset <= 365 && suggestions.length < MAX_SUGGESTIONS;
    dayOffset += 1
  ) {
    const candidateStart = requestedStart + dayOffset * DAY_MINUTES;
    if (isAvailable(candidateStart)) {
      addSuggestion(candidateStart, "Another day, same time");
    }
  }

  return suggestions;
}
