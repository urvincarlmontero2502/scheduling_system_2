import {
  canConfirmSpecialEventReallocation,
  findSpecialEventRelocationConflict,
  formatSpecialEventCandidate,
} from "../utils/specialEventReallocationUi.js";

export { canConfirmSpecialEventReallocation };

export default function SpecialEventReallocationPicker({
  plan,
  selections,
  onSelect,
  resources = [],
}) {
  const events = plan?.affected_special_events || [];

  return (
    <section
      aria-label="Special event relocation choices"
      className="w-full rounded-lg border border-amber-300 bg-amber-50 p-3 text-left"
    >
      <h3 className="text-sm font-semibold text-amber-950">
        Special event relocation required
      </h3>
      <p className="mt-1 text-xs text-amber-900">
        Choose a suggested destination for every affected special event. The
        server will recheck availability before saving anything.
      </p>
      {plan.message && (
        <p className="mt-1 text-xs text-amber-900">{plan.message}</p>
      )}
      {!plan.can_proceed && (
        <p role="alert" className="mt-2 text-xs font-semibold text-rose-700">
          At least one special event has no available placement. This booking
          cannot proceed; no changes have been saved.
        </p>
      )}
      <div className="mt-3 space-y-3">
        {events.map((event) => {
          const bookingId = String(event.booking_id);
          const candidates = (event.candidates || []).slice(0, 5);

          return (
            <fieldset
              key={bookingId}
              className="rounded-md border border-amber-200 bg-white p-3"
            >
              <legend className="px-1 text-xs font-semibold text-slate-900">
                This slot is the special event &quot;{event.name}&quot;.
              </legend>
              <p className="text-xs text-slate-700">
                Booking it moves the event. Choose where it goes:
              </p>
              {event.spans_multiple_days && (
                <p className="mt-1 text-xs font-medium text-amber-800">
                  This event spans several days. Only the affected day
                  {event.affected_dates?.length === 1 ? "" : "s"} (
                  {(event.affected_dates || []).join(", ")}) will move; the
                  remaining dates stay in place.
                </p>
              )}
              {candidates.length === 0 ? (
                <p className="mt-2 text-xs font-semibold text-rose-700">
                  No candidate place is available for this event.
                </p>
              ) : (
                <div className="mt-2 space-y-2">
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
                          disabled={Boolean(conflict)}
                          onChange={() => onSelect(bookingId, candidate)}
                          className="mt-0.5 accent-blue-700"
                        />
                        <span>
                          <span className="block font-medium">
                            {formatSpecialEventCandidate(candidate, event)}
                          </span>
                          {conflict && (
                            <span className="mt-0.5 block text-rose-700">
                              Disabled: overlaps the current pick for{" "}
                              {conflict.name || `booking #${conflict.booking_id}`}.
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
    </section>
  );
}
