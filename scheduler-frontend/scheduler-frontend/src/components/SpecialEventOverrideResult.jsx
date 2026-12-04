export default function SpecialEventOverrideResult({
  result,
  undoState,
  undoing,
  onUndo,
}) {
  if (!result) return null;

  return (
    <section
      aria-label="Special event relocation result"
      className="w-full rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-left"
    >
      <h3 className="text-sm font-semibold text-emerald-900">
        Booking confirmed and special event relocated
      </h3>
      <p className="mt-1 text-xs text-emerald-800">
        Booking #{result.bookingId} was saved. Relocation results:
      </p>
      <p className="mt-1 text-xs text-emerald-800">
        The affected requester and administrators will be notified.
      </p>
      <ul className="mt-2 space-y-1.5 text-xs text-emerald-900">
        {result.events.map((event) => {
          const candidate = event.selectedCandidate;
          const destination =
            candidate?.resources?.map((resource) => resource.name).join(", ") ||
            "the selected resource";
          const schedule = [
            candidate?.start_date,
            candidate?.start_time && candidate?.end_time
              ? `${candidate.start_time}–${candidate.end_time}`
              : "",
          ]
            .filter(Boolean)
            .join(" ");

          return (
            <li key={event.booking_id}>
              <strong>{event.name}</strong> moved to {destination}
              {schedule ? ` on ${schedule}` : ""}.
            </li>
          );
        })}
      </ul>
      {undoState?.undone ? (
        <p role="status" className="mt-2 text-xs font-medium text-emerald-800">
          Undo complete. The booking was cancelled and the special event was
          restored.
        </p>
      ) : (
        <button
          type="button"
          onClick={onUndo}
          disabled={undoing}
          className="mt-3 rounded-md border border-emerald-300 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-900 hover:bg-emerald-100 disabled:cursor-wait disabled:opacity-60"
        >
          {undoing ? "Undoing..." : "Undo booking and restore event"}
        </button>
      )}
      {undoState?.message && !undoState.undone && (
        <div role="alert" className="mt-2 rounded-md bg-rose-50 p-2 text-xs text-rose-800">
          <p className="font-semibold">{undoState.message}</p>
          {(undoState.blockers || []).map((blocker, index) => (
            <p key={`${blocker.booking_id || "blocker"}-${index}`} className="mt-1">
              {blocker.booking_id
                ? `Booking #${blocker.booking_id}: `
                : ""}
              {blocker.message || blocker.reason || "The original slot is no longer available."}
            </p>
          ))}
        </div>
      )}
    </section>
  );
}
