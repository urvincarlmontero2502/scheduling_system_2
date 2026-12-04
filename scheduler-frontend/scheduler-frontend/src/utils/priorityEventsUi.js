const STATUS_ORDER = ["planned", "needs_review", "needs_decision", "unplaced"];
const STATUS_LABELS = {
  planned: "Planned",
  needs_review: "Needs review",
  needs_decision: "Needs decision",
  unplaced: "Unplaced",
};

const dateOrdinal = (date) => {
  const [year, month, day] = String(date || "").split("-").map(Number);
  if (!year || !month || !day) return NaN;
  return Math.floor(Date.UTC(year, month - 1, day) / 86400000);
};

const toUtcMinute = (date, time, endOfDay = false) => {
  const ordinal = dateOrdinal(date);
  if (!Number.isFinite(ordinal)) return NaN;
  if (!time) return (ordinal + (endOfDay ? 1 : 0)) * 1440;
  const [hour, minute] = time.split(":").map(Number);
  if (!Number.isFinite(hour) || !Number.isFinite(minute)) return NaN;
  return ordinal * 1440 + hour * 60 + minute;
};

export function validatePriorityEventForm(form) {
  const errors = {};
  const resourceIds = form?.resource_ids || [];

  if (resourceIds.length === 0) {
    errors.resource_ids = "Select at least one resource.";
  }
  if (!form?.start_date) errors.start_date = "Choose a start date.";
  if (!form?.end_date) errors.end_date = "Choose an end date.";
  if (!form?.start_time) errors.start_time = "Choose a start time.";
  if (!form?.end_time) errors.end_time = "Choose an end time.";
  if (!String(form?.reason || "").trim()) {
    errors.reason = "Enter a reason for the priority event.";
  }

  if (form?.start_date && form?.end_date && form.end_date < form.start_date) {
    errors.end_date = "The end date must be on or after the start date.";
  } else if (
    form?.start_date &&
    form?.end_date &&
    form?.start_time &&
    form?.end_time &&
    (!Number.isFinite(toUtcMinute(form.end_date, form.end_time)) ||
      !Number.isFinite(toUtcMinute(form.start_date, form.start_time)))
  ) {
    errors.end_date = "Enter valid event dates and times.";
  } else if (
    form?.start_date &&
    form?.end_date &&
    form?.start_time &&
    form?.end_time &&
    toUtcMinute(form.end_date, form.end_time) <=
      toUtcMinute(form.start_date, form.start_time)
  ) {
    errors.end_time = "The event must end after it starts.";
  }

  return errors;
}

export function getPriorityEventCounts(plan) {
  const items = plan?.items || [];
  const counts = {};
  for (const status of STATUS_ORDER) {
    counts[status] = Number(
      plan?.summary?.[status] ??
        items.filter((item) => item.status === status).length,
    );
  }
  return counts;
}

export function getPreviewStatusLabel(status) {
  return STATUS_LABELS[status] || status;
}

export function placementsConflict(left, right, resources = []) {
  const leftResourceIds = (left?.resource_ids || []).map(Number);
  const rightResourceIds = (right?.resource_ids || []).map(Number);
  const sharedIds = leftResourceIds.filter((id) => rightResourceIds.includes(id));
  if (sharedIds.length === 0) return false;

  const leftStart = toUtcMinute(left.start_date, left.start_time);
  const leftEnd = toUtcMinute(left.end_date, left.end_time, true);
  const rightStart = toUtcMinute(right.start_date, right.start_time);
  const rightEnd = toUtcMinute(right.end_date, right.end_time, true);
  if (![leftStart, leftEnd, rightStart, rightEnd].every(Number.isFinite)) {
    return false;
  }

  return sharedIds.some((resourceId) => {
    const resource = resources.find(
      (item) => Number(item.resource_id) === resourceId,
    );
    const buffer = Number(resource?.buffer_minutes ?? 30);
    return (
      leftStart - buffer < rightEnd && leftEnd + buffer > rightStart
    );
  });
}

export function getCurrentPlacements(plan, selections = {}, decisions = {}) {
  return (plan?.items || []).flatMap((item) => {
    const id = String(item.booking_id);
    let placement = null;
    if (item.status === "planned") placement = item.proposed;
    if (item.status === "needs_review") placement = selections[id];
    if (
      item.status === "needs_decision" &&
      decisions[id] === "relocate" &&
      plan.mode === "review"
    ) {
      placement = selections[id] || item.proposed;
    }
    return placement ? [{ booking_id: item.booking_id, ...placement }] : [];
  });
}

export function findPlacementConflict(
  candidate,
  bookingId,
  plan,
  selections = {},
  decisions = {},
  resources = [],
) {
  return (
    getCurrentPlacements(plan, selections, decisions).find(
      (placement) =>
        String(placement.booking_id) !== String(bookingId) &&
        placementsConflict(candidate, placement, resources),
    ) || null
  );
}

export function canApplyPriorityEvent(
  plan,
  selections = {},
  decisions = {},
  resources = [],
) {
  if (!plan || (plan.blockers || []).length > 0) return false;

  for (const item of plan.items || []) {
    const id = String(item.booking_id);
    if (item.status === "needs_review" && !selections[id]) return false;
    if (item.status === "needs_decision") {
      const decision = decisions[id];
      if (!["relocate", "keep", "cancel"].includes(decision)) return false;
      if (
        decision === "relocate" &&
        plan.mode === "review" &&
        !selections[id]
      ) {
        return false;
      }
      if (
        decision === "relocate" &&
        plan.mode === "auto" &&
        !selections[id] &&
        !item.proposed
      ) {
        return false;
      }
    }
  }

  const placements = getCurrentPlacements(plan, selections, decisions);
  for (let index = 0; index < placements.length; index += 1) {
    for (let otherIndex = index + 1; otherIndex < placements.length; otherIndex += 1) {
      if (placementsConflict(placements[index], placements[otherIndex], resources)) {
        return false;
      }
    }
  }
  return true;
}

export function getApplyConflict(error) {
  if (error?.response?.status !== 409) return null;
  const data = error.response.data || {};
  return {
    message:
      data.message ||
      "Availability changed. Review the refreshed plan before applying.",
    plan: data.plan || null,
    nothingSaved: true,
  };
}

export function getUndoConflict(error) {
  if (error?.response?.status !== 409) return null;
  const data = error.response.data || {};
  return {
    message: data.message || "Some bookings cannot be restored yet.",
    blockers: Array.isArray(data.blockers) ? data.blockers : [],
    restorableBookingIds: Array.isArray(data.restorable_booking_ids)
      ? data.restorable_booking_ids
      : [],
    canRestoreAvailableOnly: Boolean(data.can_restore_available_only),
  };
}

export function getCandidateLabel(candidate, original, resources = []) {
  const days = dateOrdinal(candidate.start_date) - dateOrdinal(original.start_date);
  const dayLabel =
    days === 0
      ? "Same day"
      : `${Math.abs(days)} day${Math.abs(days) === 1 ? "" : "s"} ${
          days < 0 ? "earlier" : "later"
        }`;
  const originalIds = (original.resource_ids || []).map(Number).sort();
  const candidateIds = (candidate.resource_ids || []).map(Number).sort();
  const changed =
    originalIds.length !== candidateIds.length ||
    originalIds.some((id, index) => id !== candidateIds[index]);
  const resourceNames = candidateIds
    .map(
      (id) =>
        resources.find((resource) => Number(resource.resource_id) === id)?.name ||
        `Resource #${id}`,
    )
    .join(", ");
  const type =
    resources.find(
      (resource) => Number(resource.resource_id) === candidateIds[0],
    )?.type;
  const resourceLabel = changed
    ? `Other ${type === "facility" ? "facility" : "resource"} (${resourceNames})`
    : `Same resource (${resourceNames || "unchanged"})`;
  return `${dayLabel}, ${resourceLabel}, ${Number(
    candidate.minutes_moved || 0,
  )} minutes moved`;
}

export function getDateTimeLabel(slot) {
  if (!slot?.start_date) return "—";
  const startDate = new Date(`${slot.start_date}T00:00:00`).toLocaleDateString(
    "en-PH",
    { month: "short", day: "numeric", year: "numeric" },
  );
  const endDate =
    slot.end_date && slot.end_date !== slot.start_date
      ? ` – ${new Date(`${slot.end_date}T00:00:00`).toLocaleDateString("en-PH", {
          month: "short",
          day: "numeric",
          year: "numeric",
        })}`
      : "";
  const startTime = slot.start_time
    ? `, ${String(slot.start_time).slice(0, 5)}`
    : "";
  const endTime = slot.end_time
    ? `–${String(slot.end_time).slice(0, 5)}`
    : "";
  return `${startDate}${endDate}${startTime}${endTime || (startTime ? "" : ", All day")}`;
}

export function getBatchCounts(batch) {
  const moves = batch?.moves || [];
  return {
    relocated: moves.filter((move) => move.status === "moved").length,
    unplaced: moves.filter((move) => move.status === "unplaced").length,
    cancelled: moves.filter((move) => move.status === "special_event_cancelled").length,
  };
}
