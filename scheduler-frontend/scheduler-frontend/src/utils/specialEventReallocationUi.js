import { placementsConflict } from "./priorityEventsUi.js";

export function createBookingFormData(fields) {
  const formData = new FormData();
  for (const [key, value] of Object.entries(fields || {})) {
    if (value === "" || value === null || value === undefined) continue;
    if (Array.isArray(value)) {
      value.forEach((item, index) => {
        formData.append(`${key}[${index}]`, String(item));
      });
      continue;
    }
    formData.append(key, String(value));
  }
  return formData;
}

export function appendSpecialEventRelocations(formData, plan, selections = {}) {
  (plan?.affected_special_events || []).forEach((event, index) => {
    const candidate = selections[String(event.booking_id)];
    formData.append(
      `special_event_relocations[${index}][booking_id]`,
      String(event.booking_id),
    );
    (candidate?.resource_ids || []).forEach((resourceId, resourceIndex) => {
      formData.append(
        `special_event_relocations[${index}][resource_ids][${resourceIndex}]`,
        String(resourceId),
      );
    });
    for (const field of [
      "start_date",
      "end_date",
      "start_time",
      "end_time",
    ]) {
      if (candidate?.[field] !== null && candidate?.[field] !== undefined) {
        formData.append(
          `special_event_relocations[${index}][${field}]`,
          String(candidate[field]),
        );
      }
    }
  });
  return formData;
}

export function canConfirmSpecialEventReallocation(
  plan,
  selections = {},
  resources = [],
) {
  const events = plan?.affected_special_events || [];
  if (
    plan?.can_proceed !== true ||
    events.length === 0 ||
    !events.every(
      (event) =>
        (event.candidates || []).length > 0 &&
        Boolean(selections[String(event.booking_id)]),
    )
  ) {
    return false;
  }

  const placements = events.map(
    (event) => selections[String(event.booking_id)],
  );
  return placements.every((placement, index) =>
    placements
      .slice(index + 1)
      .every((otherPlacement) =>
        !placementsConflict(placement, otherPlacement, resources),
      ),
  );
}

export function findSpecialEventRelocationConflict(
  candidate,
  bookingId,
  events,
  selections = {},
  resources = [],
) {
  return (
    events.find((event) => {
      const otherId = String(event.booking_id);
      return (
        otherId !== String(bookingId) &&
        selections[otherId] &&
        placementsConflict(candidate, selections[otherId], resources)
      );
    }) || null
  );
}

export function formatSpecialEventCandidate(candidate, event) {
  const movedDays = Number(candidate?.days_moved || 0);
  const originalDate = event?.original?.start_date || "";
  const candidateDate = candidate?.start_date || "";
  const direction =
    candidateDate < originalDate
      ? "earlier"
      : candidateDate > originalDate
        ? "later"
        : "";
  const dateLabel =
    movedDays === 0
      ? "Same day"
      : `${movedDays} day${movedDays === 1 ? "" : "s"} ${direction}`;
  const resourceNames = (candidate?.resources || [])
    .map((resource) => resource.name)
    .filter(Boolean);
  const resourceLabel = candidate?.resource_changed
    ? `different resource${resourceNames.length === 1 ? "" : "s"}${
        resourceNames.length ? ` (${resourceNames.join(", ")})` : ""
      }`
    : "same resource";
  const movedMinutes = Number(candidate?.minutes_moved || 0);
  const minutesLabel = `${movedMinutes} minute${movedMinutes === 1 ? "" : "s"} moved`;
  const dateTimeLabel = [
    candidateDate,
    candidate?.start_time && candidate?.end_time
      ? `${candidate.start_time}–${candidate.end_time}`
      : "",
  ]
    .filter(Boolean)
    .join(" ");

  return [dateLabel, resourceLabel, minutesLabel, dateTimeLabel]
    .filter(Boolean)
    .join(", ");
}
