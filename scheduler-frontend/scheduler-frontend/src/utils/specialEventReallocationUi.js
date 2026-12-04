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

export function appendSpecialEventRelocations(
  formData,
  plan,
  selections = {},
  relocationMonth = plan?.relocation_month,
) {
  if (relocationMonth) {
    formData.append("special_event_relocation_month", relocationMonth);
  }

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
      "relocation_month",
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

export function createDefaultSpecialEventReallocationChoices(plan) {
  return (plan?.affected_special_events || []).reduce((choices, event) => {
    const candidates = event.candidates || [];
    const candidate = candidates.find((option) => option.is_default) || candidates[0];
    if (candidate) choices[String(event.booking_id)] = candidate;
    return choices;
  }, {});
}

export function createSpecialEventReallocationState(error) {
  const plan = error?.plan;
  if (error?.type !== "needs_reallocation" || !plan) return null;

  return {
    plan,
    choices: createDefaultSpecialEventReallocationChoices(plan),
    relocationMonth:
      plan.relocation_month ||
      plan.affected_special_events?.[0]?.relocation_month ||
      "",
    notice:
      error.message === "That place is no longer available. Please choose again."
        ? error.message
        : "",
  };
}

export function shouldShowBookingConflict(conflict, isSuperAdmin, reallocationPlan) {
  return Boolean(conflict && !(isSuperAdmin && reallocationPlan));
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
  const startDate = formatSpecialEventDate(
    candidate?.start_date || candidate?.date,
  );
  const endDate = formatSpecialEventDate(candidate?.end_date);
  const date =
    endDate && endDate !== startDate
      ? `${startDate} to ${endDate}`
      : startDate;
  const startTime = formatSpecialEventTime(candidate?.start_time);
  const endTime = formatSpecialEventTime(candidate?.end_time);
  const resourceName =
    candidate?.resource_name ||
    (candidate?.resources || [])
      .map((resource) => resource.name)
      .filter(Boolean)
      .join(", ") ||
    "Available resource";
  const affectedDate =
    event?.affected_dates?.[0] || event?.original?.start_date || "";
  const [year, month] = String(affectedDate).slice(0, 10).split("-").map(Number);
  const nextMonth = year && month
    ? new Date(Date.UTC(year, month, 1)).toISOString().slice(0, 7)
    : "";
  const dateNote = candidate?.is_default
    ? candidate?.date_adjusted
      ? " (date adjusted)"
      : candidate?.relocation_month === nextMonth
        ? " (same date and time next month)"
        : " (default date and time in selected month)"
    : candidate?.date_adjusted
      ? " (date adjusted)"
      : "";

  return `${date}, ${startTime} to ${endTime}, ${resourceName}${dateNote}`;
}

export function formatSpecialEventDate(date) {
  if (!date) return "";
  const [year, month, day] = String(date).slice(0, 10).split("-").map(Number);
  return new Date(Date.UTC(year, month - 1, day)).toLocaleDateString("en-US", {
    month: "short",
    day: "numeric",
    year: "numeric",
    timeZone: "UTC",
  });
}

export function formatSpecialEventTime(time) {
  if (!time) return "";
  const match = String(time).match(/^(\d{1,2}):(\d{2})/);
  if (!match) return String(time);
  const date = new Date(Date.UTC(2000, 0, 1, Number(match[1]), Number(match[2])));
  return date.toLocaleTimeString("en-US", {
    hour: "numeric",
    minute: "2-digit",
    timeZone: "UTC",
  });
}
