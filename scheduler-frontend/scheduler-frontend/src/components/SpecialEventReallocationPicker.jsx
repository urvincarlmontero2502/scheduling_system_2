import {
  canConfirmSpecialEventReallocation,
  findSpecialEventRelocationConflict,
  formatSpecialEventCandidate,
  formatSpecialEventDate,
  formatSpecialEventTime,
} from "../utils/specialEventReallocationUi.js";

export { canConfirmSpecialEventReallocation };

function formatOriginalSlot(event) {
  const original = event?.original || {};
  const startDate = formatSpecialEventDate(original.start_date);
  const endDate = formatSpecialEventDate(original.end_date);
  const dates =
    startDate === endDate ? startDate : `${startDate} to ${endDate}`;
  const startTime = formatSpecialEventTime(original.start_time);
  const endTime = formatSpecialEventTime(original.end_time);

  return `${dates}, ${startTime} to ${endTime}`;
}

export default function SpecialEventReallocationPicker({
  plan,
  selections,
  onSelect,
  resources = [],
  relocationMonth,
  onMonthChange,
  onConfirm,
  onBack,
  reason,
  onReasonChange,
  notice = "",
  submitting = false,
}) {
  const events = plan?.affected_special_events || [];
  const canConfirm = canConfirmSpecialEventReallocation(
    plan,
    selections,
    resources,
  );
  const hasReason = Boolean(reason?.trim());
  const title =
    events.length === 1
      ? `Move the special event '${events[0].name}'`
      : "Move special events";

  return (
    <div
      className="fixed inset-0 z-[60] flex items-center justify-center bg-black/60 p-4"
      onClick={(event) => {
        event.stopPropagation();
        onBack();
      }}
    >
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="special-event-relocation-title"
        className="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-xl bg-white shadow-2xl"
        onClick={(event) => event.stopPropagation()}
      >
        <header className="border-b border-gray-200 px-5 py-4">
          <h2
            id="special-event-relocation-title"
            className="text-base font-semibold text-ink"
          >
            {title}
          </h2>
          <p className="mt-1 text-xs text-steel">
            Choose where the event should move. Availability will be checked
            again when you confirm.
          </p>
        </header>

        <div className="overflow-y-auto px-5 py-4">
          <label className="block text-xs font-medium text-ink">
            Relocation month
            <input
              type="month"
              required
              value={relocationMonth || ""}
              onChange={(event) => onMonthChange(event.target.value)}
              disabled={submitting}
              className="mt-1 block w-full rounded-md border border-line px-3 py-2 text-sm outline-none focus:border-brand"
            />
          </label>

          {notice && (
            <p role="status" className="mt-3 rounded-md bg-blue-50 p-2 text-xs text-blue-900">
              {notice}
            </p>
          )}
          {plan?.message && !notice && (
            <p className="mt-3 text-xs text-steel">{plan.message}</p>
          )}
          {!plan?.can_proceed && events.length > 0 && (
            <p role="alert" className="mt-3 text-xs font-semibold text-rose-700">
              At least one special event has no available placement for this
              month. Choose another month to try again.
            </p>
          )}

          {events.length === 0 && !notice && (
            <p className="mt-3 text-xs text-steel">
              No special-event relocation candidates are available for this
              month. Choose another month.
            </p>
          )}

          <div className="mt-4 space-y-3">
            {events.map((event) => {
              const bookingId = String(event.booking_id);
              const candidates = event.candidates || [];

              return (
                <fieldset
                  key={bookingId}
                  className="rounded-md border border-amber-200 bg-amber-50/50 p-3"
                >
                  <legend className="px-1 text-sm font-semibold text-ink">
                    {event.name}
                  </legend>
                  <p className="text-xs text-steel">
                    Current: {formatOriginalSlot(event)}
                    {event.original?.resources?.length
                      ? `, ${event.original.resources.map((resource) => resource.name).join(", ")}`
                      : ""}
                  </p>
                  {event.spans_multiple_days && (
                    <p className="mt-1 text-xs font-medium text-amber-800">
                      This event spans several days. Only the affected days
                      move together.
                    </p>
                  )}
                  {candidates.length === 0 ? (
                    <p className="mt-2 text-xs font-semibold text-rose-700">
                      No candidates are available this month. Choose another
                      month.
                    </p>
                  ) : (
                    <div className="mt-3 space-y-2">
                      {candidates.map((candidate, index) => {
                        const conflict = findSpecialEventRelocationConflict(
                          candidate,
                          bookingId,
                          events,
                          selections,
                          resources,
                        );
                        const selected =
                          selections[bookingId] === candidate ||
                          JSON.stringify(selections[bookingId]) ===
                            JSON.stringify(candidate);
                        const radioId = `relocation-${bookingId}-${index}`;

                        return (
                          <label
                            key={radioId}
                            htmlFor={radioId}
                            className={`flex gap-2 rounded-md border p-2 text-xs ${
                              conflict
                                ? "cursor-not-allowed border-slate-200 bg-slate-100 text-slate-500"
                                : "cursor-pointer border-slate-200 text-slate-800 hover:border-brand"
                            }`}
                          >
                            <input
                              id={radioId}
                              type="radio"
                              name={`relocation-${bookingId}`}
                              checked={selected}
                              disabled={Boolean(conflict || submitting)}
                              onChange={() => onSelect(bookingId, candidate)}
                              className="mt-0.5 accent-blue-700"
                            />
                            <span className="font-medium">
                              {formatSpecialEventCandidate(candidate, event)}
                              {conflict && (
                                <span className="mt-0.5 block font-normal text-rose-700">
                                  This choice overlaps the current selection
                                  for{" "}
                                  {conflict.name ||
                                    `booking #${conflict.booking_id}`}
                                  .
                                </span>
                              )}
                            </span>
                          </label>
                        );
                      })}
                    </div>
                  )}
                </fieldset>
              );
            })}
          </div>

          <label className="mt-4 block text-xs font-medium text-ink">
            Reason for moving the special event
            <textarea
              required
              maxLength={200}
              rows={2}
              value={reason}
              onChange={(event) => onReasonChange(event.target.value)}
              disabled={submitting}
              className="mt-1 block w-full resize-y rounded-md border border-line px-3 py-2 text-sm outline-none focus:border-brand"
            />
          </label>
        </div>

        <footer className="flex justify-end gap-2 border-t border-gray-200 px-5 py-3">
          <button
            type="button"
            onClick={onBack}
            disabled={submitting}
            className="rounded-md border border-line px-4 py-2 text-sm font-medium text-steel hover:bg-slate-50"
          >
            Back
          </button>
          <button
            type="button"
            onClick={onConfirm}
            disabled={!canConfirm || !hasReason || submitting}
            className="rounded-md bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
          >
            {submitting ? "Confirming..." : "Confirm"}
          </button>
        </footer>
      </section>
    </div>
  );
}
