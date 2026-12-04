import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import {
  ArrowLeft,
  ArrowRight,
  CalendarDays,
  Check,
  LoaderCircle,
  MoveRight,
  Sparkles,
  X,
} from "lucide-react";
import * as api from "../api/endpoints";
import { useToast } from "./Toast";

function localMonthValue(date = new Date()) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}`;
}

function nextMonthValue(monthValue) {
  if (!monthValue) return "";
  const [year, month] = monthValue.split("-").map(Number);
  const next = new Date(year, month, 1);
  return localMonthValue(next);
}

function monthParts(monthValue) {
  const [year, month] = monthValue.split("-").map(Number);
  return { year, month };
}

function eventKey(event) {
  return `template-${event.template_id}`;
}

function dateLabel(date) {
  return new Date(`${date}T00:00:00`).toLocaleDateString("en-PH", {
    month: "short",
    day: "numeric",
    year: "numeric",
  });
}

function slotKey(resourceId, date) {
  return `${resourceId}|${date}`;
}

function errorMessage(error, fallback) {
  const data = error?.response?.data;
  const firstValidationError = Object.values(data?.errors || {}).flat()[0];
  return firstValidationError || data?.message || fallback;
}

export default function SpecialEventsMoveModal({ open, onClose }) {
  const toast = useToast();
  const toastRef = useRef(toast);
  toastRef.current = toast;
  const [months, setMonths] = useState([]);
  const [sourceMonth, setSourceMonth] = useState("");
  const [selectedEventKeys, setSelectedEventKeys] = useState([]);
  const [selectedDates, setSelectedDates] = useState([]);
  const [targetMonth, setTargetMonth] = useState("");
  const [step, setStep] = useState(1);
  const [plan, setPlan] = useState(null);
  const [choices, setChoices] = useState({});
  const [loadingSources, setLoadingSources] = useState(false);
  const [checking, setChecking] = useState(false);
  const [applying, setApplying] = useState(false);
  const [error, setError] = useState("");

  const selectedSource = months.find((month) => month.value === sourceMonth);
  const events = selectedSource?.events || [];
  const selectableEvents = events.filter((event) => event.template_id != null);
  const availableDates = useMemo(() => {
    const counts = new Map();
    events.forEach((event) => {
      (event.dates || []).forEach(({ date, reservation_count }) => {
        counts.set(
          date,
          (counts.get(date) || 0) + Number(reservation_count || 0),
        );
      });
    });
    return [...counts.entries()]
      .sort(([left], [right]) => left.localeCompare(right))
      .map(([date, reservationCount]) => ({ date, reservationCount }));
  }, [events]);
  const allEventKeys = selectableEvents.map(eventKey);
  const allDateValues = availableDates.map(({ date }) => date);
  const allEventsSelected = selectedEventKeys.length === allEventKeys.length;
  const allDatesSelected = selectedDates.length === allDateValues.length;
  const todayMonth = localMonthValue();
  const targetIsValid =
    Boolean(targetMonth) &&
    targetMonth !== sourceMonth &&
    targetMonth >= todayMonth;
  const selectionIsValid =
    selectedDates.length > 0 &&
    (selectableEvents.length === 0 || selectedEventKeys.length > 0);
  const reviewItems = (plan?.items || []).filter(
    (item) => item.status === "needs_review",
  );
  const allReviewsChosen = reviewItems.every(
    (item) => Boolean(choices[item.booking_id]),
  );

  const setSourceSelection = useCallback((month) => {
    setSourceMonth(month?.value || "");
    setSelectedEventKeys((month?.events || [])
      .filter((event) => event.template_id != null)
      .map(eventKey));
    setSelectedDates([
      ...new Set((month?.events || []).flatMap((event) =>
        (event.dates || []).map(({ date }) => date),
      )),
    ].sort());
    setTargetMonth(nextMonthValue(month?.value || ""));
    setPlan(null);
    setChoices({});
    setError("");
    setStep(1);
  }, []);

  const loadSources = useCallback(async () => {
    setLoadingSources(true);
    setError("");
    try {
      const response = await api.fetchSpecialEventMoveSources();
      const nextMonths = Array.isArray(response?.data?.months)
        ? response.data.months
        : [];
      setMonths(nextMonths);
      setSourceSelection(nextMonths[0]);
    } catch (loadError) {
      setError(errorMessage(loadError, "Unable to load upcoming special events."));
    } finally {
      setLoadingSources(false);
    }
  }, [setSourceSelection]);

  useEffect(() => {
    if (open) loadSources();
  }, [loadSources, open]);

  const changeSourceMonth = (value) => {
    const month = months.find((item) => item.value === value);
    setSourceSelection(month);
  };

  const toggleEvent = (key) => {
    setSelectedEventKeys((current) =>
      current.includes(key)
        ? current.filter((value) => value !== key)
        : [...current, key],
    );
    setPlan(null);
    setChoices({});
  };

  const toggleDate = (date) => {
    setSelectedDates((current) =>
      current.includes(date)
        ? current.filter((value) => value !== date)
        : [...current, date].sort(),
    );
    setPlan(null);
    setChoices({});
  };

  const buildSelectionPayload = () => {
    const source = monthParts(sourceMonth);
    const target = monthParts(targetMonth);
    const selectedEvents = selectableEvents.filter((event) =>
      selectedEventKeys.includes(eventKey(event)),
    );

    return {
      source_year: source.year,
      source_month: source.month,
      target_year: target.year,
      target_month: target.month,
      ...(allEventsSelected
        ? {}
        : { template_ids: selectedEvents.map((event) => Number(event.template_id)) }),
      ...(allDatesSelected ? {} : { dates: selectedDates }),
    };
  };

  const checkAvailability = async () => {
    setChecking(true);
    setError("");
    setChoices({});
    try {
      const response = await api.previewSpecialEventMove(buildSelectionPayload());
      setPlan(response?.data || null);
      setStep(3);
    } catch (previewError) {
      setError(errorMessage(previewError, "Unable to check availability."));
    } finally {
      setChecking(false);
    }
  };

  const chooseSuggestion = (bookingId, suggestion) => {
    setChoices((current) => ({ ...current, [bookingId]: suggestion }));
  };

  const useBestSuggestions = () => {
    const reviewIds = new Set(reviewItems.map((item) => String(item.booking_id)));
    const usedSlots = new Set(
      (plan?.items || [])
        .filter((item) => item.status === "ready")
        .map((item) =>
          slotKey(
            item.proposed.resource.resource_id,
            item.proposed.dates.start_date,
          ),
        ),
    );
    Object.entries(choices).forEach(([bookingId, choice]) => {
      if (!reviewIds.has(bookingId)) {
        usedSlots.add(slotKey(choice.resource_id, choice.date));
      }
    });
    const nextChoices = Object.fromEntries(
      Object.entries(choices).filter(([bookingId]) => !reviewIds.has(bookingId)),
    );

    reviewItems.forEach((item) => {
      const suggestion = (item.suggestions || []).find((candidate) => {
        const key = slotKey(candidate.resource_id, candidate.date);
        if (usedSlots.has(key)) return false;
        usedSlots.add(key);
        return true;
      });
      if (suggestion) nextChoices[item.booking_id] = suggestion;
    });

    setChoices(nextChoices);
  };

  const applyMove = async () => {
    setApplying(true);
    setError("");
    const resolutions = Object.entries(choices).map(([bookingId, choice]) => ({
      booking_id: Number(bookingId),
      resource_id: Number(choice.resource_id),
      date: choice.date,
    }));

    try {
      const response = await api.applySpecialEventMove({
        ...buildSelectionPayload(),
        resolutions,
      });
      const movedCount = response?.data?.summary?.total || 0;
      const recurrenceMessage =
        typeof response?.data?.recurring_schedule_updated === "boolean"
          ? response.data.recurring_schedule_updated
            ? " The annual schedule and future reservations were updated."
            : " The recurring schedule was not changed for this move."
          : "";
      window.dispatchEvent(new Event("bookingUpdated"));
      toastRef.current.success(
        `Moved ${movedCount} special event reservation${movedCount === 1 ? "" : "s"}.${recurrenceMessage}`,
      );
      handleClose();
    } catch (applyError) {
      const freshPlan = applyError?.response?.data;
      if (Array.isArray(freshPlan?.items)) {
        setPlan(freshPlan);
        const refreshedChoices = {};
        freshPlan.items
          .filter((item) => item.status === "resolved")
          .forEach((item) => {
            refreshedChoices[item.booking_id] = {
              resource_id: item.proposed.resource.resource_id,
              date: item.proposed.dates.start_date,
            };
          });
        setChoices(refreshedChoices);
        setStep(3);
      }
      setError(
        errorMessage(
          applyError,
          "The move could not be applied. Review the refreshed availability.",
        ),
      );
    } finally {
      setApplying(false);
    }
  };

  const handleClose = () => {
    setPlan(null);
    setChoices({});
    setError("");
    setStep(1);
    onClose();
  };

  if (!open) return null;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-3 backdrop-blur-sm">
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="special-events-move-title"
        className="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl"
      >
        <header className="flex items-start justify-between border-b border-slate-100 px-5 py-4">
          <div>
            <p className="flex items-center gap-2 text-[10px] font-bold uppercase tracking-[0.14em] text-purple-700">
              <Sparkles size={14} />
              Calendar management
            </p>
            <h2
              id="special-events-move-title"
              className="mt-1 text-lg font-semibold text-slate-900"
            >
              Move special events
            </h2>
            <p className="mt-1 text-xs text-slate-500">
              Review availability before changing any reservations.
            </p>
          </div>
          <button
            type="button"
            onClick={handleClose}
            aria-label="Close special event move"
            className="rounded-lg p-2 text-slate-500 transition hover:bg-slate-100 hover:text-slate-800"
          >
            <X size={18} />
          </button>
        </header>

        <div className="flex items-center gap-2 border-b border-slate-100 px-5 py-3">
          {["Source", "Target", "Review"].map((label, index) => {
            const number = index + 1;
            const active = step === number;
            const complete = step > number;
            return (
              <div
                key={label}
                className={`flex items-center gap-2 text-xs ${
                  active || complete ? "text-purple-800" : "text-slate-400"
                }`}
              >
                <span
                  className={`flex h-6 w-6 items-center justify-center rounded-full text-[10px] font-bold ${
                    active
                      ? "bg-purple-700 text-white"
                      : complete
                        ? "bg-purple-100 text-purple-800"
                        : "bg-slate-100 text-slate-500"
                  }`}
                >
                  {complete ? <Check size={13} /> : number}
                </span>
                <span className="hidden font-semibold sm:inline">{label}</span>
                {number < 3 && (
                  <span className="mx-1 h-px w-8 bg-slate-200 sm:w-12" />
                )}
              </div>
            );
          })}
        </div>

        <div className="min-h-0 flex-1 overflow-y-auto p-5">
          {error && (
            <div
              role="alert"
              className="mb-4 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700"
            >
              {error}
            </div>
          )}

          {loadingSources ? (
            <div className="flex items-center justify-center gap-2 py-16 text-sm text-slate-500">
              <LoaderCircle size={17} className="animate-spin" />
              Loading upcoming events...
            </div>
          ) : months.length === 0 ? (
            <div className="rounded-xl border border-dashed border-slate-200 px-4 py-10 text-center">
              <CalendarDays className="mx-auto mb-2 text-purple-400" size={24} />
              <p className="text-sm font-semibold text-slate-700">
                No upcoming special-event reservations
              </p>
              <p className="mt-1 text-xs text-slate-500">
                There are no future occurrences available to move.
              </p>
            </div>
          ) : step === 1 ? (
            <section aria-label="Choose source reservations" className="space-y-5">
              <label className="block space-y-1.5">
                <span className="text-xs font-medium text-slate-700">
                  Source month
                </span>
                <select
                  value={sourceMonth}
                  onChange={(event) => changeSourceMonth(event.target.value)}
                  className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm outline-none focus:border-purple-400 focus:ring-2 focus:ring-purple-100"
                >
                  {months.map((month) => (
                    <option key={month.value} value={month.value}>
                      {month.label} ({month.reservation_count} reservations)
                    </option>
                  ))}
                </select>
              </label>

              {selectableEvents.length > 0 ? (
                <fieldset className="space-y-2">
                  <legend className="flex w-full items-center justify-between text-xs font-semibold text-slate-700">
                    <span>Events</span>
                    <span className="font-normal text-slate-500">
                      {selectedEventKeys.length} of {selectableEvents.length} selected
                    </span>
                  </legend>
                  <div className="max-h-44 space-y-1 overflow-y-auto rounded-xl border border-slate-200 p-2">
                    {selectableEvents.map((event) => {
                      const key = eventKey(event);
                      return (
                        <label
                          key={key}
                          className="flex cursor-pointer items-start gap-2 rounded-lg px-2 py-2 text-xs hover:bg-purple-50"
                        >
                          <input
                            type="checkbox"
                            checked={selectedEventKeys.includes(key)}
                            onChange={() => toggleEvent(key)}
                            className="mt-0.5 accent-purple-700"
                          />
                          <span className="min-w-0 flex-1">
                            <span className="block truncate font-semibold text-slate-800">
                              {event.event_name}
                            </span>
                            <span className="text-[10px] text-slate-500">
                              {event.reservation_count} reservations across{" "}
                              {(event.dates || []).length} day
                              {(event.dates || []).length === 1 ? "" : "s"}
                            </span>
                          </span>
                        </label>
                      );
                    })}
                  </div>
                  {events.some((event) => event.template_id == null) && (
                    <p className="text-[10px] leading-relaxed text-amber-700">
                      Some legacy reservations have no event template. They are included when moving the whole month; for a day-only move, keep all events selected and choose the desired day.
                    </p>
                  )}
                </fieldset>
              ) : (
                <p className="rounded-lg bg-slate-50 p-3 text-xs text-slate-500">
                  Select the dates to move.
                </p>
              )}

              <fieldset className="space-y-2">
                <legend className="flex w-full items-center justify-between text-xs font-semibold text-slate-700">
                  <span>Days</span>
                  <span className="font-normal text-slate-500">
                    {selectedDates.length} of {allDateValues.length} selected
                  </span>
                </legend>
                <div className="flex flex-wrap gap-2">
                  {availableDates.map(({ date, reservationCount }) => {
                    const selected = selectedDates.includes(date);
                    return (
                      <button
                        key={date}
                        type="button"
                        aria-pressed={selected}
                        onClick={() => toggleDate(date)}
                        className={`rounded-lg border px-3 py-2 text-left transition ${
                          selected
                            ? "border-purple-300 bg-purple-50 text-purple-900"
                            : "border-slate-200 bg-white text-slate-600 hover:border-purple-200"
                        }`}
                      >
                        <span className="block text-xs font-semibold">
                          {date.slice(-2)}
                        </span>
                        <span className="block text-[9px]">
                          {reservationCount} booking{reservationCount === 1 ? "" : "s"}
                        </span>
                      </button>
                    );
                  })}
                </div>
                <p className="text-[10px] text-slate-500">
                  Leave every event and day checked to move the whole month.
                </p>
              </fieldset>
            </section>
          ) : step === 2 ? (
            <section aria-label="Choose target month" className="mx-auto max-w-lg space-y-5">
              <div className="rounded-xl border border-purple-100 bg-purple-50/60 p-4">
                <p className="text-xs font-semibold text-purple-950">
                  Moving from {selectedSource?.label || sourceMonth}
                </p>
                <p className="mt-1 text-xs text-purple-800">
                  {selectedDates.length} selected day{selectedDates.length === 1 ? "" : "s"} ·{" "}
                  {selectedSource?.reservation_count || 0} reservations in this month
                </p>
              </div>

              <label className="block space-y-1.5">
                <span className="text-xs font-medium text-slate-700">
                  Target month
                </span>
                <input
                  type="month"
                  min={todayMonth}
                  value={targetMonth}
                  onChange={(event) => {
                    setTargetMonth(event.target.value);
                    setError("");
                  }}
                  className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-purple-400 focus:ring-2 focus:ring-purple-100"
                />
              </label>
              {targetMonth && targetMonth === sourceMonth && (
                <p className="text-xs text-rose-600">
                  Choose a month different from the source month.
                </p>
              )}
              {targetMonth && targetMonth < todayMonth && (
                <p className="text-xs text-rose-600">
                  The target month cannot be in the past.
                </p>
              )}
              <p className="text-xs leading-relaxed text-slate-500">
                Reservations will keep their time and resource when available. Any unavailable slot must be resolved before the move can be applied.
              </p>
            </section>
          ) : (
            <section aria-label="Review move plan" className="space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-purple-100 bg-purple-50/60 p-3">
                <div>
                  <p className="text-sm font-semibold text-purple-950">
                    {plan?.source_label} → {plan?.target_label}
                  </p>
                  <p className="mt-1 text-[11px] text-purple-800">
                    {plan?.summary?.ready || 0} free · {plan?.summary?.needs_review || 0} need a decision ·{" "}
                    {plan?.summary?.total || 0} total
                  </p>
                </div>
                {reviewItems.length > 0 && (
                  <button
                    type="button"
                    onClick={useBestSuggestions}
                    className="rounded-lg border border-purple-200 bg-white px-3 py-2 text-[11px] font-semibold text-purple-800 transition hover:bg-purple-100"
                  >
                    Use the best suggestion for every conflict
                  </button>
                )}
              </div>

              {(plan?.items || []).length === 0 ? (
                <p className="rounded-xl border border-dashed border-slate-200 p-5 text-center text-xs text-slate-500">
                  No upcoming reservations match this selection.
                </p>
              ) : (
                <div className="space-y-3">
                  {plan.items.map((item) => {
                    const needsDecision = item.status === "needs_review";
                    const isResolved = item.status === "resolved";
                    return (
                      <article
                        key={item.booking_id}
                        className="rounded-xl border border-slate-200 p-4"
                      >
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <div className="min-w-0">
                            <h3 className="truncate text-sm font-semibold text-slate-900">
                              {item.event_name}
                            </h3>
                            <p className="mt-1 text-[11px] text-slate-500">
                              {item.resource?.name || "Resource"} ·{" "}
                              {dateLabel(item.original.dates.start_date)} ·{" "}
                              {item.original.times.start_time}–{item.original.times.end_time}
                            </p>
                          </div>
                          <span
                            className={`shrink-0 rounded-full px-2.5 py-1 text-[10px] font-semibold ${
                              needsDecision
                                ? "bg-amber-100 text-amber-800"
                                : isResolved
                                  ? "bg-blue-100 text-blue-800"
                                  : "bg-emerald-100 text-emerald-800"
                            }`}
                          >
                            {needsDecision ? "Needs decision" : isResolved ? "Resolved" : "Free"}
                          </span>
                        </div>

                        <div className="mt-3 flex flex-wrap items-center gap-2 text-[11px]">
                          <span className="text-slate-500">Proposed:</span>
                          <span className="font-medium text-slate-800">
                            {item.proposed.resource?.name} ·{" "}
                            {dateLabel(item.proposed.dates.start_date)} ·{" "}
                            {item.proposed.times.start_time}–{item.proposed.times.end_time}
                          </span>
                          {item.proposed.date_adjusted && (
                            <span className="rounded bg-indigo-50 px-2 py-0.5 text-[9px] font-semibold text-indigo-700">
                              Date adjusted
                            </span>
                          )}
                        </div>

                        {needsDecision && (
                          <div className="mt-3 border-t border-slate-100 pt-3">
                            <p className="text-xs font-semibold text-amber-800">
                              {item.message || "Choose a safe alternative."}
                            </p>
                            {item.conflicts?.length > 0 && (
                              <div className="mt-2 space-y-1 rounded-lg bg-rose-50 p-2.5 text-[10px] text-rose-800">
                                {item.conflicts.map((conflict) => (
                                  <p key={conflict.booking_id}>
                                    Conflicts with <strong>{conflict.name || "an existing booking"}</strong>
                                    {conflict.purpose ? ` — ${conflict.purpose}` : ""}
                                    {conflict.priority_tier != null
                                      ? ` (Tier ${conflict.priority_tier})`
                                      : ""}
                                  </p>
                                ))}
                              </div>
                            )}
                            {(item.suggestions || []).length > 0 ? (
                              <fieldset className="mt-3 space-y-2">
                                <legend className="text-[11px] font-semibold text-slate-700">
                                  Choose an alternative
                                </legend>
                                {item.suggestions.map((suggestion) => {
                                  const selected =
                                    Number(choices[item.booking_id]?.resource_id) ===
                                      Number(suggestion.resource_id) &&
                                    choices[item.booking_id]?.date === suggestion.date;
                                  const alreadyChosenElsewhere = Object.entries(choices).some(
                                    ([bookingId, choice]) =>
                                      bookingId !== String(item.booking_id) &&
                                      slotKey(choice.resource_id, choice.date) ===
                                        slotKey(suggestion.resource_id, suggestion.date),
                                  );
                                  return (
                                    <label
                                      key={`${suggestion.resource_id}-${suggestion.date}`}
                                      className={`flex cursor-pointer items-start gap-2 rounded-lg border p-2.5 text-[11px] transition ${
                                        selected
                                          ? "border-purple-300 bg-purple-50"
                                          : "border-slate-200 hover:border-purple-200"
                                      }`}
                                    >
                                      <input
                                        type="radio"
                                        name={`move-resolution-${item.booking_id}`}
                                        checked={selected}
                                        disabled={alreadyChosenElsewhere}
                                        onChange={() =>
                                          chooseSuggestion(item.booking_id, suggestion)
                                        }
                                        className="mt-0.5 accent-purple-700 disabled:cursor-not-allowed"
                                      />
                                      <span>
                                        <span className="font-semibold text-slate-800">
                                          {suggestion.resource?.name}
                                        </span>
                                        <span className="text-slate-600">
                                          {" "}· {dateLabel(suggestion.date)} ·{" "}
                                          {suggestion.start_time}–{suggestion.end_time}
                                        </span>
                                      </span>
                                    </label>
                                  );
                                })}
                              </fieldset>
                            ) : (
                              <p className="mt-2 text-[11px] text-slate-500">
                                No safe alternatives were found. Go back and choose a different target month.
                              </p>
                            )}
                          </div>
                        )}
                      </article>
                    );
                  })}
                </div>
              )}
            </section>
          )}
        </div>

        <footer className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-100 px-5 py-4">
          <div>
            {step > 1 && (
              <button
                type="button"
                onClick={() => {
                  setStep(step === 3 ? 2 : 1);
                  setError("");
                }}
                disabled={checking || applying}
                className="inline-flex items-center gap-1 rounded-lg px-3 py-2 text-xs font-semibold text-slate-600 transition hover:bg-slate-100 disabled:opacity-50"
              >
                <ArrowLeft size={14} />
                Back
              </button>
            )}
          </div>

          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={handleClose}
              disabled={checking || applying}
              className="rounded-lg border border-slate-200 px-3 py-2 text-xs font-semibold text-slate-600 transition hover:bg-slate-50 disabled:opacity-50"
            >
              Cancel
            </button>
            {step === 1 && (
              <button
                type="button"
                onClick={() => {
                  setStep(2);
                  setError("");
                }}
                disabled={!selectionIsValid}
                className="inline-flex items-center gap-2 rounded-lg bg-purple-700 px-4 py-2 text-xs font-semibold text-white transition hover:bg-purple-800 disabled:cursor-not-allowed disabled:opacity-50"
              >
                Choose target
                <ArrowRight size={14} />
              </button>
            )}
            {step === 2 && (
              <button
                type="button"
                onClick={checkAvailability}
                disabled={checking || !targetIsValid || !selectionIsValid}
                className="inline-flex items-center gap-2 rounded-lg bg-purple-700 px-4 py-2 text-xs font-semibold text-white transition hover:bg-purple-800 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {checking ? (
                  <LoaderCircle size={14} className="animate-spin" />
                ) : (
                  <CalendarDays size={14} />
                )}
                {checking ? "Checking..." : "Check availability"}
              </button>
            )}
            {step === 3 && (
              <button
                type="button"
                onClick={applyMove}
                disabled={
                  applying ||
                  checking ||
                  !plan?.items?.length ||
                  !allReviewsChosen
                }
                className="inline-flex items-center gap-2 rounded-lg bg-purple-700 px-4 py-2 text-xs font-semibold text-white transition hover:bg-purple-800 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {applying ? (
                  <LoaderCircle size={14} className="animate-spin" />
                ) : (
                  <MoveRight size={14} />
                )}
                {applying
                  ? "Moving..."
                  : `Move ${plan?.summary?.total || 0} reservation${plan?.summary?.total === 1 ? "" : "s"}`}
              </button>
            )}
          </div>
        </footer>
      </section>
    </div>
  );
}
