const ACTIVE_STATUSES = new Set(["pending", "approved"]);

function toMinutes(date, time, isEnd = false) {
  const datePart = String(date || "").split("T")[0];
  const dayStart = Date.parse(`${datePart}T00:00:00Z`);
  if (!Number.isFinite(dayStart)) return null;

  const match = String(time || "").match(/^(\d{1,2}):(\d{2})/);
  const timeMinutes = match
    ? Number(match[1]) * 60 + Number(match[2])
    : isEnd
      ? 24 * 60
      : 0;

  return dayStart / 60000 + timeMinutes;
}

function bookingUsesResource(booking, resourceId) {
  const ids = [
    booking.resource_id,
    booking.item_id,
    ...(Array.isArray(booking.resource_ids) ? booking.resource_ids : []),
    ...(Array.isArray(booking.vehicles)
      ? booking.vehicles.map((vehicle) => vehicle.resource_id || vehicle.id)
      : []),
  ];

  return ids.some((id) => id != null && String(id) === String(resourceId));
}

export function findAvailableAlternativeResources({
  resources = [],
  bookings = [],
  selectedResourceIds = [],
  startDate,
  endDate,
  startTime,
  endTime,
}) {
  const requestedStart = toMinutes(startDate, startTime);
  const requestedEnd = toMinutes(endDate, endTime, true);
  if (requestedStart === null || requestedEnd === null || requestedEnd <= requestedStart) {
    return [];
  }

  const selectedIds = new Set(selectedResourceIds.map(String));

  return resources
    .filter((resource) => {
      const resourceId = resource.resource_id || resource.id;
      if (
        resourceId == null ||
        selectedIds.has(String(resourceId)) ||
        String(resource.status || "").toLowerCase() === "maintenance"
      ) {
        return false;
      }

      const configuredBuffer = Number(resource.buffer_minutes ?? 30);
      const bufferMinutes = Number.isFinite(configuredBuffer)
        ? Math.max(0, configuredBuffer)
        : 30;
      return !bookings.some((booking) => {
        if (
          !ACTIVE_STATUSES.has(String(booking.status || "").toLowerCase()) ||
          !bookingUsesResource(booking, resourceId)
        ) {
          return false;
        }

        const bookingStart = toMinutes(booking.start_date, booking.start_time);
        const bookingEnd = toMinutes(
          booking.end_date || booking.start_date,
          booking.end_time,
          true,
        );
        if (bookingStart === null || bookingEnd === null) return true;

        return (
          Math.max(requestedStart, bookingStart - bufferMinutes) <
          Math.min(requestedEnd, bookingEnd + bufferMinutes)
        );
      });
    })
    .sort((left, right) => String(left.name || "").localeCompare(String(right.name || "")))
    .slice(0, 3);
}
