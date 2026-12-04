import { useState } from "react";
import * as api from "../api/endpoints";
import { X } from "lucide-react";

export default function SpecialEventOverrideResult({
  result,
  onDismiss,
}) {
  const [undoState, setUndoState] = useState(null);
  const [undoing, setUndoing] = useState(false);

  if (!result) return null;

  const handleUndo = async () => {
    if (!result.batchId || undoing) return;

    setUndoing(true);
    setUndoState(null);
    try {
      const { data } = await api.undoPriorityEvent(result.batchId);
      setUndoState({
        undone: Boolean(data?.undone),
        message: data?.message || "",
        blockers: data?.blockers || [],
      });
      if (data?.undone) {
        window.dispatchEvent(new Event("bookingUpdated"));
      }
    } catch (error) {
      const data = error?.response?.data || {};
      setUndoState({
        undone: false,
        message:
          data.message || "Undo failed. The booking and event were not changed.",
        blockers: data.blockers || [],
      });
    } finally {
      setUndoing(false);
    }
  };

  return (
    <div className="fixed bottom-4 right-4 z-[60] w-[min(90vw,28rem)]">
      <section
        aria-label="Special event relocation result"
        className="max-h-[75vh] overflow-y-auto rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-left shadow-xl"
      >
        <div className="flex items-start justify-between gap-3">
          <h3 className="text-sm font-semibold text-emerald-900">
            Booking confirmed and special event relocated
          </h3>
          <button
            type="button"
            aria-label="Dismiss relocation result"
            onClick={onDismiss}
            className="shrink-0 rounded p-0.5 text-emerald-800/70 hover:bg-emerald-100 hover:text-emerald-900"
          >
            <X size={15} />
          </button>
        </div>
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
            onClick={handleUndo}
            disabled={undoing}
            className="mt-3 rounded-md border border-emerald-300 bg-white px-3 py-1.5 text-xs font-semibold text-emerald-900 hover:bg-emerald-100 disabled:cursor-wait disabled:opacity-60"
          >
            {undoing ? "Undoing..." : "Undo booking and restore event"}
          </button>
        )}
        {undoState?.message && !undoState.undone && (
          <div
            role="alert"
            className="mt-2 rounded-md bg-rose-50 p-2 text-xs text-rose-800"
          >
            <p className="font-semibold">{undoState.message}</p>
            {(undoState.blockers || []).map((blocker, index) => (
              <p
                key={`${blocker.booking_id || "blocker"}-${index}`}
                className="mt-1"
              >
                {blocker.booking_id ? `Booking #${blocker.booking_id}: ` : ""}
                {blocker.message ||
                  blocker.reason ||
                  "The original slot is no longer available."}
              </p>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}
