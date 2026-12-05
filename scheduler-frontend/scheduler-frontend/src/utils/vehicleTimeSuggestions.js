import { dateTimeToMinutes } from "./resourcePricing.js";
import { getBookingResourceIds } from "./bookingResources.js";

const DAY_MINUTES = 24 * 60;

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

export function getVehicleTimeSuggestions({
  bookings = [],
  vehicles = [],
  startDate,
  endDate,
  startTime,
  endTime,
}) {
  const requestedStart = dateTimeToMinutes(startDate, startTime);
  const requestedEnd = dateTimeToMinutes(endDate, endTime, true);
  if (
    requestedStart === null ||
    requestedEnd === null ||
    requestedEnd <= requestedStart ||
    vehicles.length === 0
  ) {
    return [];
  }

  const busyIntervals = [];
  for (const booking of bookings) {
    if (!isApprovedStatus(booking.status)) continue;

    const bookingResourceIds = getBookingResourceIds(booking);
    const matchedVehicles = vehicles.filter((vehicle) =>
      bookingResourceIds.includes(
        String(vehicle.resource_id || vehicle.id),
      ),
    );
    if (matchedVehicles.length === 0) continue;

    const bookingStart = dateTimeToMinutes(booking.start_date, booking.start_time);
    const bookingEnd = dateTimeToMinutes(
      booking.end_date || booking.start_date,
      booking.end_time,
      true,
    );
    if (bookingStart === null || bookingEnd === null) return [];

    for (const vehicle of matchedVehicles) {
      const configuredBuffer = Number(vehicle.buffer_minutes ?? 30);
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
  const duration = requestedEnd - requestedStart;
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

  const requestedDayEnd =
    Math.floor(requestedStart / DAY_MINUTES) * DAY_MINUTES + DAY_MINUTES;
  let sameDayStart = requestedStart;
  while (sameDayStart + duration <= requestedDayEnd) {
    const overlappingIntervals = busyIntervals.filter(
      ([busyStart, busyEnd]) =>
        sameDayStart < busyEnd && sameDayStart + duration > busyStart,
    );
    if (overlappingIntervals.length === 0) {
      if (sameDayStart > requestedStart) {
        addSuggestion(sameDayStart, "Same date, later time");
      }
      break;
    }

    const nextStart = Math.max(...overlappingIntervals.map(([, end]) => end));
    if (nextStart <= sameDayStart) break;
    sameDayStart = nextStart;
  }

  for (let dayOffset = 1; dayOffset <= 365; dayOffset += 1) {
    const candidateStart = requestedStart + dayOffset * DAY_MINUTES;
    if (isAvailable(candidateStart)) {
      addSuggestion(candidateStart, "Another day, same time");
      break;
    }
  }

  return suggestions;
}
