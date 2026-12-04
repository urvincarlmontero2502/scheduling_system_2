import { useEffect, useState } from "react";
import { Navigate } from "react-router-dom";
import {
  AlertTriangle,
  CalendarPlus,
  CheckCircle2,
  Clock3,
  LoaderCircle,
  RotateCcw,
  ShieldAlert,
  X,
  Zap,
} from "lucide-react";
import * as api from "../api/endpoints";
import { useAuth } from "../context/AuthContext";
import {
  canApplyPriorityEvent,
  findPlacementConflict,
  getApplyConflict,
  getBatchCounts,
  getCandidateLabel,
  getCurrentPlacements,
  getDateTimeLabel,
  getPriorityEventCounts,
  getPreviewStatusLabel,
  getUndoConflict,
  validatePriorityEventForm,
} from "../utils/priorityEventsUi";

const STATUS_STYLES = {
  planned: "bg-emerald-50 text-emerald-700 ring-emerald-200",
  needs_review: "bg-blue-50 text-blue-700 ring-blue-200",
  needs_decision: "bg-amber-50 text-amber-800 ring-amber-200",
  unplaced: "bg-rose-50 text-rose-700 ring-rose-200",
};

function localDateValue() {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, "0")}-${String(
    now.getDate(),
  ).padStart(2, "0")}`;
}

function asArray(response, key) {
  const data = response?.data;
  if (Array.isArray(data)) return data;
  if (Array.isArray(data?.[key])) return data[key];
  if (Array.isArray(data?.data)) return data.data;
  return [];
}

function errorMessage(error, fallback) {
  const data = error?.response?.data;
  const firstValidationError = Object.values(data?.errors || {}).flat()[0];
  return firstValidationError || data?.message || error?.message || fallback;
}

function resourceNames(resourceIds, resources) {
  return (resourceIds || [])
    .map((id) => {
      const resource = resources.find(
        (item) => Number(item.resource_id) === Number(id),
      );
      return resource?.name || `Resource #${id}`;
    })
    .join(", ") || "Unknown resource";
}

function getHistoryDate(value) {
  if (!value) return "Unknown date";
  const parsed = new Date(value);
  return Number.isNaN(parsed.getTime())
    ? value
    : parsed.toLocaleString("en-PH", {
        dateStyle: "medium",
        timeStyle: "short",
      });
}

function getUserLabel(batch, usersById) {
  const actor = usersById[String(batch.created_by)];
  return (
    actor?.full_name ||
    actor?.name ||
    actor?.username ||
    (batch.created_by ? `Administrator #${batch.created_by}` : "Unknown")
  );
}

function PriorityEventModal({ title, children, onClose, footer }) {
  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/45 p-4"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget) onClose();
      }}>
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby="priority-event-modal-title"
        className="w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-start justify-between gap-4">
          <h2
            id="priority-event-modal-title"
            className="text-lg font-semibold text-slate-900">
            {title}
          </h2>
          <button
            type="button"
            onClick={onClose}
            className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
            aria-label="Close dialog">
            <X size={18} />
          </button>
        </div>
        <div className="mt-4 text-sm text-slate-600">{children}</div>
        {footer ? <div className="mt-6 flex justify-end gap-3">{footer}</div> : null}
      </section>
    </div>
  );
}

function SummaryCards({ plan }) {
  const counts = getPriorityEventCounts(plan);
  return (
    <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
      {[
        ["Planned", counts.planned, "text-emerald-700"],
        ["Needs review", counts.needs_review, "text-blue-700"],
        ["Needs decision", counts.needs_decision, "text-amber-700"],
        ["Unplaced", counts.unplaced, "text-rose-700"],
      ].map(([label, count, color]) => (
        <div
          key={label}
          className="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
          <p className="text-xs font-medium uppercase tracking-wide text-slate-500">
            {label}
          </p>
          <p className={`mt-1 text-2xl font-semibold ${color}`}>{count}</p>
        </div>
      ))}
    </div>
  );
}

function HistoryCard({ batch, resources, usersById, onUndo, undoing }) {
  const counts = getBatchCounts(batch);
  const remaining = batch.remaining_bookings || [];
  const canUndo = ["applied", "partially_undone"].includes(batch.status);
  const statusLabel = batch.status?.replaceAll("_", " ") || "unknown";

  return (
    <article className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
      <div className="flex flex-col gap-3 md:flex-row md:items-start md:justify-between">
        <div className="min-w-0">
          <div className="flex flex-wrap items-center gap-2">
            <h3 className="font-semibold text-slate-900">
              {batch.reason || "Priority event"}
            </h3>
            <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs capitalize text-slate-700">
              {statusLabel}
            </span>
          </div>
          <p className="mt-1 text-xs text-slate-500">
            {getHistoryDate(batch.created_at)} · Run by {getUserLabel(batch, usersById)}
          </p>
          <p className="mt-2 text-sm text-slate-600">
            Resources: {resourceNames(batch.resource_ids, resources)}
          </p>
          <p className="mt-1 text-xs text-slate-500">
            {counts.relocated} relocated · {counts.unplaced} unplaced ·{" "}
            {counts.cancelled} special events cancelled
          </p>
        </div>
        {canUndo ? (
          <button
            type="button"
            onClick={() => onUndo(batch)}
            disabled={undoing}
            className="inline-flex shrink-0 items-center justify-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50">
            {undoing ? (
              <LoaderCircle size={16} className="animate-spin" />
            ) : (
              <RotateCcw size={16} />
            )}
            {batch.status === "partially_undone" ? "Undo remaining" : "Undo"}
          </button>
        ) : null}
      </div>
      {batch.status === "partially_undone" && remaining.length > 0 ? (
        <div className="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3">
          <p className="text-xs font-semibold uppercase tracking-wide text-amber-900">
            Remaining bookings
          </p>
          <ul className="mt-2 space-y-1 text-sm text-amber-900">
            {remaining.map((booking) => (
              <li key={booking.booking_id}>
                Booking #{booking.booking_id} — {booking.status}
                {booking.undo_status ? ` (${booking.undo_status.replaceAll("_", " ")})` : ""}
              </li>
            ))}
          </ul>
        </div>
      ) : null}
    </article>
  );
}

export default function PriorityEvents() {
  const { user } = useAuth();
  const isAdmin = user?.role === "admin";
  const today = localDateValue();
  const [form, setForm] = useState({
    resource_ids: [],
    start_date: today,
    end_date: today,
    start_time: "08:00",
    end_time: "17:00",
    reason: "",
    mode: "auto",
  });
  const [resources, setResources] = useState([]);
  const [usersById, setUsersById] = useState({});
  const [batches, setBatches] = useState([]);
  const [plan, setPlan] = useState(null);
  const [selections, setSelections] = useState({});
  const [decisions, setDecisions] = useState({});
  const [resourceLoading, setResourceLoading] = useState(true);
  const [historyLoading, setHistoryLoading] = useState(true);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [applying, setApplying] = useState(false);
  const [undoingBatchId, setUndoingBatchId] = useState(null);
  const [pageError, setPageError] = useState("");
  const [historyError, setHistoryError] = useState("");
  const [userLookupError, setUserLookupError] = useState("");
  const [previewError, setPreviewError] = useState("");
  const [applyError, setApplyError] = useState("");
  const [batchResult, setBatchResult] = useState(null);
  const [applyConfirmationOpen, setApplyConfirmationOpen] = useState(false);
  const [undoConfirmation, setUndoConfirmation] = useState(null);
  const [undoFeedback, setUndoFeedback] = useState(null);

  const formErrors = validatePriorityEventForm(form);
  const formIsValid = Object.keys(formErrors).length === 0;
  const canApply = canApplyPriorityEvent(plan, selections, decisions, resources);

  useEffect(() => {
    if (!isAdmin) return undefined;
    let active = true;
    setResourceLoading(true);
    setPageError("");
    api
      .fetchResources()
      .then((response) => {
        if (active) setResources(asArray(response, "resources"));
      })
      .catch((error) => {
        if (active) {
          setPageError(errorMessage(error, "Could not load resources."));
        }
      })
      .finally(() => {
        if (active) setResourceLoading(false);
      });

    api
      .fetchUsers()
      .then((response) => {
        if (!active) return;
        const users = asArray(response, "users");
        setUsersById(
          Object.fromEntries(
            users.map((entry) => [
              String(entry.user_id ?? entry.id),
              entry,
            ]),
          ),
        );
      })
      .catch(() => {
        if (active) {
          setUserLookupError(
            "Administrator names could not be loaded; batch history will show user IDs.",
          );
        }
      });

    return () => {
      active = false;
    };
  }, [isAdmin]);

  const refreshHistory = async () => {
    setHistoryLoading(true);
    setHistoryError("");
    try {
      const response = await api.fetchPriorityEventHistory();
      const history = response?.data?.batches;
      if (!Array.isArray(history)) {
        throw new Error("The batch history response was not a list.");
      }
      setBatches(history);
    } catch (error) {
      setHistoryError(errorMessage(error, "Could not load priority-event history."));
    } finally {
      setHistoryLoading(false);
    }
  };

  useEffect(() => {
    if (!isAdmin) return undefined;
    let active = true;
    setHistoryLoading(true);
    api
      .fetchPriorityEventHistory()
      .then((response) => {
        if (!active) return;
        if (!Array.isArray(response?.data?.batches)) {
          throw new Error("The batch history response was not a list.");
        }
        setBatches(response.data.batches);
        setHistoryError("");
      })
      .catch((error) => {
        if (active) {
          setHistoryError(
            errorMessage(error, "Could not load priority-event history."),
          );
        }
      })
      .finally(() => {
        if (active) setHistoryLoading(false);
      });
    return () => {
      active = false;
    };
  }, [isAdmin]);

  if (!isAdmin) return <Navigate to="/" replace />;

  const clearPlan = () => {
    setPlan(null);
    setSelections({});
    setDecisions({});
    setPreviewError("");
    setApplyError("");
    setBatchResult(null);
  };

  const updateForm = (key, value) => {
    setForm((current) => ({ ...current, [key]: value }));
    clearPlan();
  };

  const inputPayload = () => ({
    ...form,
    resource_ids: form.resource_ids.map(Number),
  });

  const previewEvent = async (event) => {
    event.preventDefault();
    if (!formIsValid || resourceLoading) return;
    setPreviewLoading(true);
    setPreviewError("");
    setApplyError("");
    setBatchResult(null);
    setPlan(null);
    setSelections({});
    setDecisions({});
    try {
      const response = await api.previewPriorityEvent(inputPayload());
      setPlan(response?.data || null);
      if (!response?.data) {
        setPreviewError("The preview response did not contain a plan.");
      }
    } catch (error) {
      setPreviewError(errorMessage(error, "Could not preview the priority event."));
    } finally {
      setPreviewLoading(false);
    }
  };

  const chooseDecision = (bookingId, action) => {
    const id = String(bookingId);
    setApplyError("");
    setDecisions((current) => ({ ...current, [id]: action }));
    if (action !== "relocate") {
      setSelections((current) => {
        const next = { ...current };
        delete next[id];
        return next;
      });
    }
  };

  const chooseCandidate = (bookingId, candidate) => {
    setApplyError("");
    setSelections((current) => ({
      ...current,
      [String(bookingId)]: candidate,
    }));
  };

  const candidateConflict = (item, candidate) =>
    findPlacementConflict(
      candidate,
      item.booking_id,
      plan,
      selections,
      decisions,
      resources,
    );

  const buildApplyPayload = () => {
    const payload = inputPayload();
    const specialEventDecisions = (plan?.items || [])
      .filter((item) => item.status === "needs_decision")
      .map((item) => ({
        booking_id: Number(item.booking_id),
        action: decisions[String(item.booking_id)],
      }));
    const resolutions =
      plan?.mode === "review"
        ? (plan.items || [])
            .filter(
              (item) =>
                item.status === "needs_review" ||
                (item.status === "needs_decision" &&
                  decisions[String(item.booking_id)] === "relocate"),
            )
            .map((item) => {
              const candidate = selections[String(item.booking_id)];
              return {
                booking_id: Number(item.booking_id),
                resource_ids: candidate.resource_ids.map(Number),
                start_date: candidate.start_date,
                end_date: candidate.end_date,
                start_time: candidate.start_time || null,
                end_time: candidate.end_time || null,
              };
            })
        : [];
    if (specialEventDecisions.length > 0) {
      payload.special_event_decisions = specialEventDecisions;
    }
    if (resolutions.length > 0) payload.resolutions = resolutions;
    return payload;
  };

  const applyEvent = async () => {
    if (!canApply || applying) return;
    setApplying(true);
    setApplyError("");
    try {
      const response = await api.applyPriorityEvent(buildApplyPayload());
      setBatchResult(response.data);
      setApplyConfirmationOpen(false);
      setPlan(null);
      setSelections({});
      setDecisions({});
      await refreshHistory();
    } catch (error) {
      const conflict = getApplyConflict(error);
      if (conflict) {
        if (conflict.plan) {
          setPlan(conflict.plan);
          setSelections({});
          setDecisions({});
        }
        setApplyError(
          `${conflict.message} Nothing was saved. Review the refreshed plan and choose again.`,
        );
      } else {
        setApplyError(errorMessage(error, "Could not apply the priority event."));
      }
    } finally {
      setApplying(false);
      setApplyConfirmationOpen(false);
    }
  };

  const undoBatch = async (batchId, restoreAvailableOnly = false) => {
    setUndoingBatchId(String(batchId));
    setUndoFeedback(null);
    try {
      const response = await api.undoPriorityEvent(batchId, restoreAvailableOnly);
      setUndoFeedback({
        type: "success",
        message: response?.data?.message || "The batch undo completed.",
      });
      setUndoConfirmation(null);
      await refreshHistory();
    } catch (error) {
      const conflict = getUndoConflict(error);
      setUndoConfirmation(null);
      if (conflict) {
        setUndoFeedback({
          type: "blocked",
          batchId,
          ...conflict,
        });
      } else {
        setUndoFeedback({
          type: "error",
          message: errorMessage(error, "Could not undo this priority-event batch."),
        });
      }
    } finally {
      setUndoingBatchId(null);
    }
  };

  const currentPlacements = getCurrentPlacements(plan, selections, decisions);
  const unplacedItems = (plan?.items || []).filter(
    (item) => item.status === "unplaced",
  );

  return (
    <main className="mx-auto max-w-7xl space-y-6 p-4 md:p-6">
      <header className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <div className="flex items-center gap-2">
            <Zap size={22} className="text-amber-500" aria-hidden="true" />
            <h1 className="text-2xl font-semibold text-slate-900">Priority events</h1>
          </div>
          <p className="mt-1 max-w-3xl text-sm text-slate-600">
            Reserve resources for urgent activities, review affected bookings, and
            keep a reversible batch history.
          </p>
        </div>
        <span className="inline-flex w-fit items-center gap-2 rounded-full bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-800 ring-1 ring-amber-200">
          <ShieldAlert size={14} />
          Super admin only
        </span>
      </header>

      {pageError ? (
        <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
          {pageError}
        </div>
      ) : null}
      {userLookupError ? (
        <div role="status" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          {userLookupError}
        </div>
      ) : null}

      <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm md:p-6">
        <div className="mb-5 flex items-center gap-2">
          <CalendarPlus size={19} className="text-emerald-700" />
          <h2 className="text-lg font-semibold text-slate-900">Plan a priority event</h2>
        </div>
        <form onSubmit={previewEvent} className="space-y-5">
          <div>
            <label
              htmlFor="priority-resources"
              className="mb-1.5 block text-sm font-medium text-slate-700">
              Resources
            </label>
            <select
              id="priority-resources"
              multiple
              value={form.resource_ids.map(String)}
              disabled={resourceLoading}
              onChange={(event) =>
                updateForm(
                  "resource_ids",
                  Array.from(event.target.selectedOptions, (option) =>
                    Number(option.value),
                  ),
                )
              }
              className="min-h-28 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-100 disabled:bg-slate-50">
              {resources.map((resource) => (
                <option key={resource.resource_id} value={resource.resource_id}>
                  {resource.name} ({resource.type || "resource"}
                  {resource.status ? ` · ${resource.status}` : ""})
                </option>
              ))}
            </select>
            {resourceLoading ? (
              <p className="mt-1 text-xs text-slate-500">Loading resources…</p>
            ) : null}
            {formErrors.resource_ids ? (
              <p className="mt-1 text-xs text-rose-700">{formErrors.resource_ids}</p>
            ) : null}
            <p className="mt-1 text-xs text-slate-500">
              Use Ctrl or Command to select more than one resource.
            </p>
          </div>

          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {[
              ["start_date", "Start date", "date"],
              ["start_time", "Start time", "time"],
              ["end_date", "End date", "date"],
              ["end_time", "End time", "time"],
            ].map(([name, label, type]) => (
              <div key={name}>
                <label
                  htmlFor={`priority-${name}`}
                  className="mb-1.5 block text-sm font-medium text-slate-700">
                  {label}
                </label>
                <input
                  id={`priority-${name}`}
                  type={type}
                  value={form[name]}
                  required
                  onChange={(event) => updateForm(name, event.target.value)}
                  className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-100"
                />
                {formErrors[name] ? (
                  <p className="mt-1 text-xs text-rose-700">{formErrors[name]}</p>
                ) : null}
              </div>
            ))}
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <label
                htmlFor="priority-reason"
                className="mb-1.5 block text-sm font-medium text-slate-700">
                Reason
              </label>
              <textarea
                id="priority-reason"
                required
                maxLength={500}
                rows={3}
                value={form.reason}
                onChange={(event) => updateForm("reason", event.target.value)}
                placeholder="Explain why this activity needs the selected resources."
                className="w-full resize-y rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-100"
              />
              {formErrors.reason ? (
                <p className="mt-1 text-xs text-rose-700">{formErrors.reason}</p>
              ) : null}
            </div>
            <div>
              <label
                htmlFor="priority-mode"
                className="mb-1.5 block text-sm font-medium text-slate-700">
                Placement mode
              </label>
              <select
                id="priority-mode"
                value={form.mode}
                onChange={(event) => updateForm("mode", event.target.value)}
                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-100">
                <option value="auto">Auto — system places the best candidates</option>
                <option value="review">Review — I choose from suggestions</option>
              </select>
              <p className="mt-2 text-xs text-slate-500">
                Review mode requires a choice for each booking that needs review.
              </p>
            </div>
          </div>

          {previewError ? (
            <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
              {previewError}
            </div>
          ) : null}

          <button
            type="submit"
            disabled={!formIsValid || resourceLoading || previewLoading}
            className="inline-flex items-center gap-2 rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">
            {previewLoading ? (
              <LoaderCircle size={16} className="animate-spin" />
            ) : (
              <Clock3 size={16} />
            )}
            Preview
          </button>
        </form>
      </section>

      {plan ? (
        <section className="space-y-4">
          <SummaryCards plan={plan} />
          {applyError ? (
            <div role="alert" className="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
              {applyError}
            </div>
          ) : null}
          {(plan.blockers || []).length > 0 ? (
            <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-4">
              <p className="font-semibold text-rose-900">The priority event has blockers</p>
              <ul className="mt-2 list-inside list-disc space-y-1 text-sm text-rose-800">
                {plan.blockers.map((blocker, index) => (
                  <li key={`${blocker.resource_id || blocker.booking_id}-${index}`}>
                    {blocker.message || blocker.reason}
                  </li>
                ))}
              </ul>
            </div>
          ) : null}

          {unplacedItems.length > 0 ? (
            <div className="rounded-xl border border-rose-300 bg-rose-50 p-4">
              <div className="flex items-start gap-3">
                <AlertTriangle size={19} className="mt-0.5 shrink-0 text-rose-700" />
                <div>
                  <h3 className="font-semibold text-rose-900">
                    {unplacedItems.length} booking{unplacedItems.length === 1 ? "" : "s"} have no placement
                  </h3>
                  <p className="mt-1 text-sm text-rose-800">
                    These bookings will be marked unplaced, not cancelled. The
                    requester and administrators will be notified if you apply.
                  </p>
                  <ul className="mt-3 space-y-2 text-sm text-rose-900">
                    {unplacedItems.map((item) => (
                      <li key={item.booking_id}>
                        <strong>Booking #{item.booking_id}</strong>:{" "}
                        {item.reason ||
                          item.message ||
                          "No candidate passed the operating-hours, blocked-date, resource-status, and conflict/buffer checks in the planner's search window."}
                      </li>
                    ))}
                  </ul>
                </div>
              </div>
            </div>
          ) : null}

          <div className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
            <div className="border-b border-slate-200 px-4 py-3">
              <h2 className="font-semibold text-slate-900">Affected bookings</h2>
              <p className="mt-1 text-xs text-slate-500">
                Tiers are visible only in this super-admin view. The server
                revalidates every placement before saving.
              </p>
            </div>
            <div className="overflow-x-auto">
              <table className="min-w-[1120px] w-full divide-y divide-slate-200 text-left text-sm">
                <thead className="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                  <tr>
                    <th className="px-4 py-3">Booking</th>
                    <th className="px-4 py-3">Tier</th>
                    <th className="px-4 py-3">Original place</th>
                    <th className="px-4 py-3">Proposed place</th>
                    <th className="px-4 py-3">Status / decision</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100 align-top">
                  {(plan.items || []).map((item) => {
                    const id = String(item.booking_id);
                    const selectedPlacement = selections[id] || item.proposed;
                    const originalResources = resourceNames(
                      item.original?.resource_ids,
                      resources,
                    );
                    const placementText = selectedPlacement
                      ? `${resourceNames(selectedPlacement.resource_ids, resources)} · ${getDateTimeLabel(selectedPlacement)}`
                      : item.status === "unplaced"
                        ? "No available placement"
                        : item.status === "needs_decision"
                          ? decisions[id] === "keep"
                            ? "Keep original booking; event rejected for this resource"
                            : decisions[id] === "cancel"
                              ? "Cancel one-time special event"
                              : decisions[id] === "relocate"
                                ? "Choose a relocation"
                                : "Choose relocate, keep, or cancel"
                          : item.status === "needs_review"
                            ? "Choose a candidate"
                            : "—";
                    return (
                      <tr key={item.booking_id}>
                        <td className="px-4 py-4">
                          <p className="font-medium text-slate-900">
                            {item.purpose || `Booking #${item.booking_id}`}
                          </p>
                          <p className="mt-1 text-xs text-slate-500">
                            Booking #{item.booking_id}
                            {item.is_special_event ? " · Special event" : ""}
                          </p>
                        </td>
                        <td className="px-4 py-4">
                          <span className="rounded-md bg-violet-50 px-2 py-1 text-xs font-semibold text-violet-800">
                            Tier {item.priority_tier ?? "—"}
                          </span>
                        </td>
                        <td className="px-4 py-4 text-slate-700">
                          <p>{originalResources}</p>
                          <p className="mt-1 text-xs text-slate-500">
                            {getDateTimeLabel(item.original)}
                          </p>
                        </td>
                        <td className="px-4 py-4 text-slate-700">
                          <p>{placementText}</p>
                          {item.status === "needs_review" && selectedPlacement ? (
                            <p className="mt-1 text-xs text-slate-500">
                              {getCandidateLabel(selectedPlacement, item.original, resources)}
                            </p>
                          ) : null}
                          {item.status === "needs_decision" &&
                          decisions[id] === "relocate" &&
                          plan.mode === "auto" &&
                          item.proposed ? (
                            <p className="mt-1 text-xs text-slate-500">
                              Best candidate selected automatically; the server will
                              recompute and validate it during apply.
                            </p>
                          ) : null}
                        </td>
                        <td className="px-4 py-4">
                          <span
                            className={`inline-flex rounded-full px-2.5 py-1 text-xs font-medium ring-1 ${
                              STATUS_STYLES[item.status] ||
                              "bg-slate-100 text-slate-700 ring-slate-200"
                            }`}>
                            {getPreviewStatusLabel(item.status)}
                          </span>

                          {item.status === "needs_review" ? (
                            <fieldset className="mt-3 space-y-2">
                              <legend className="sr-only">
                                Candidate placements for booking {item.booking_id}
                              </legend>
                              {(item.candidates || []).map((candidate, index) => {
                                const conflict = candidateConflict(item, candidate);
                                const candidateValue = `${candidate.resource_ids.join(",")}|${candidate.start_date}|${candidate.start_time || ""}`;
                                const selectedValue = selections[id]
                                  ? `${selections[id].resource_ids.join(",")}|${selections[id].start_date}|${selections[id].start_time || ""}`
                                  : "";
                                return (
                                  <label
                                    key={`${candidateValue}-${index}`}
                                    className={`flex gap-2 rounded-lg border p-2 text-xs ${
                                      conflict
                                        ? "cursor-not-allowed border-slate-200 bg-slate-50 text-slate-400"
                                        : "cursor-pointer border-slate-200 hover:border-emerald-400"
                                    }`}>
                                    <input
                                      type="radio"
                                      name={`candidate-${item.booking_id}`}
                                      value={candidateValue}
                                      checked={selectedValue === candidateValue}
                                      disabled={Boolean(conflict)}
                                      onChange={() =>
                                        chooseCandidate(item.booking_id, candidate)
                                      }
                                      className="mt-0.5 accent-emerald-700"
                                    />
                                    <span>
                                      <span className="block font-medium">
                                        {getCandidateLabel(
                                          candidate,
                                          item.original,
                                          resources,
                                        )}
                                      </span>
                                      <span className="mt-0.5 block text-slate-500">
                                        {resourceNames(candidate.resource_ids, resources)} ·{" "}
                                        {getDateTimeLabel(candidate)}
                                      </span>
                                      {conflict ? (
                                        <span className="mt-0.5 block font-medium text-rose-700">
                                          Conflicts with the current pick for booking #
                                          {conflict.booking_id}.
                                        </span>
                                      ) : null}
                                    </span>
                                  </label>
                                );
                              })}
                              {(item.candidates || []).length === 0 ? (
                                <p className="text-xs text-slate-500">
                                  No candidate suggestions were returned.
                                </p>
                              ) : null}
                            </fieldset>
                          ) : null}

                          {item.status === "needs_decision" ? (
                            <div className="mt-3 space-y-2">
                              <p className="text-xs text-slate-600">
                                This one-time special event needs an explicit choice.
                                Keeping it rejects the priority event for its resource.
                              </p>
                              {["relocate", "keep", "cancel"].map((action) => (
                                <label
                                  key={action}
                                  className="flex items-center gap-2 text-xs capitalize text-slate-700">
                                  <input
                                    type="radio"
                                    name={`decision-${item.booking_id}`}
                                    value={action}
                                    checked={decisions[id] === action}
                                    onChange={() =>
                                      chooseDecision(item.booking_id, action)
                                    }
                                    className="accent-emerald-700"
                                  />
                                  {action}
                                </label>
                              ))}
                              {decisions[id] === "relocate" &&
                              plan.mode === "review" ? (
                                <fieldset className="space-y-2 border-l-2 border-amber-300 pl-3">
                                  <legend className="text-xs font-medium text-slate-700">
                                    Select a relocation
                                  </legend>
                                  {(item.candidates || []).map((candidate, index) => {
                                    const conflict = candidateConflict(item, candidate);
                                    const candidateValue = `${candidate.resource_ids.join(",")}|${candidate.start_date}|${candidate.start_time || ""}`;
                                    const selectedValue = selections[id]
                                      ? `${selections[id].resource_ids.join(",")}|${selections[id].start_date}|${selections[id].start_time || ""}`
                                      : "";
                                    return (
                                      <label
                                        key={`${candidateValue}-${index}`}
                                        className={`flex gap-2 rounded-lg border p-2 text-xs ${
                                          conflict
                                            ? "cursor-not-allowed border-slate-200 bg-slate-50 text-slate-400"
                                            : "cursor-pointer border-slate-200 hover:border-emerald-400"
                                        }`}>
                                        <input
                                          type="radio"
                                          name={`candidate-${item.booking_id}`}
                                          value={candidateValue}
                                          checked={selectedValue === candidateValue}
                                          disabled={Boolean(conflict)}
                                          onChange={() =>
                                            chooseCandidate(item.booking_id, candidate)
                                          }
                                          className="mt-0.5 accent-emerald-700"
                                        />
                                        <span>
                                          <span className="block font-medium">
                                            {getCandidateLabel(
                                              candidate,
                                              item.original,
                                              resources,
                                            )}
                                          </span>
                                          {conflict ? (
                                            <span className="block text-rose-700">
                                              Conflicts with booking #{conflict.booking_id}.
                                            </span>
                                          ) : null}
                                        </span>
                                      </label>
                                    );
                                  })}
                                </fieldset>
                              ) : null}
                            </div>
                          ) : null}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>

          {currentPlacements.length > 1 ? (
            <p className="text-xs text-slate-500">
              Candidate selections are checked for same-resource overlaps and
              resource buffer minutes. Server-side validation remains authoritative.
            </p>
          ) : null}

          <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
            <button
              type="button"
              onClick={() => setApplyConfirmationOpen(true)}
              disabled={!canApply || applying}
              className="inline-flex items-center justify-center gap-2 rounded-lg bg-emerald-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">
              <CheckCircle2 size={16} />
              Apply priority event
            </button>
            {!canApply ? (
              <p className="text-xs text-slate-500">
                Choose all review placements and explicitly decide every one-time
                special event. Conflicting picks and server blockers must be resolved.
              </p>
            ) : null}
          </div>
        </section>
      ) : null}

      {batchResult ? (
        <section
          role="status"
          className="rounded-xl border border-emerald-300 bg-emerald-50 p-4">
          <h2 className="font-semibold text-emerald-900">
            Priority event applied
          </h2>
          <p className="mt-1 text-sm text-emerald-800">
            Batch {batchResult.batch_id} · {batchResult.summary?.relocated || 0}{" "}
            relocated · {batchResult.summary?.unplaced || 0} unplaced ·{" "}
            {batchResult.summary?.cancelled_special_events || 0} special events cancelled
          </p>
          <p className="mt-1 text-xs text-emerald-800">
            The batch and its undo action are recorded in history below.
          </p>
        </section>
      ) : null}

      <section className="space-y-3">
        <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <h2 className="text-xl font-semibold text-slate-900">Batch history</h2>
            <p className="mt-1 text-sm text-slate-600">
              Review applied batches and undo a batch once, or restore only the
              bookings whose original slots remain available.
            </p>
          </div>
          <button
            type="button"
            onClick={refreshHistory}
            disabled={historyLoading}
            className="inline-flex w-fit items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-white disabled:opacity-50">
            {historyLoading ? (
              <LoaderCircle size={15} className="animate-spin" />
            ) : (
              <RotateCcw size={15} />
            )}
            Refresh history
          </button>
        </div>

        {historyError ? (
          <div role="alert" className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">
            {historyError}
          </div>
        ) : null}
        {undoFeedback ? (
          <div
            role={undoFeedback.type === "blocked" || undoFeedback.type === "error" ? "alert" : "status"}
            className={`rounded-xl border p-4 ${
              undoFeedback.type === "success"
                ? "border-emerald-200 bg-emerald-50 text-emerald-900"
                : "border-amber-300 bg-amber-50 text-amber-950"
            }`}>
            <p className="font-semibold">{undoFeedback.message}</p>
            {undoFeedback.blockers?.length > 0 ? (
              <>
                <p className="mt-2 text-sm">
                  Nothing was undone. These bookings cannot return to their
                  original slots yet:
                </p>
                <ul className="mt-2 space-y-1 text-sm">
                  {undoFeedback.blockers.map((blocker) => (
                    <li key={blocker.booking_id}>
                      Booking #{blocker.booking_id} ({blocker.booking_name || "booking"}) —{" "}
                      {blocker.reason?.replaceAll("_", " ")}
                      {blocker.conflicting_booking_ids?.length
                        ? `; conflicts with ${blocker.conflicting_booking_ids.map((id) => `#${id}`).join(", ")}`
                        : ""}
                    </li>
                  ))}
                </ul>
              </>
            ) : null}
            {undoFeedback.type === "blocked" &&
            undoFeedback.canRestoreAvailableOnly ? (
              <button
                type="button"
                onClick={() =>
                  undoBatch(undoFeedback.batchId, true)
                }
                disabled={Boolean(undoingBatchId)}
                className="mt-3 rounded-lg bg-amber-800 px-3 py-2 text-sm font-semibold text-white hover:bg-amber-900 disabled:opacity-50">
                Restore only the bookings that can be restored
              </button>
            ) : null}
            <button
              type="button"
              onClick={() => setUndoFeedback(null)}
              className="ml-3 text-sm underline underline-offset-2">
              Dismiss
            </button>
          </div>
        ) : null}

        {historyLoading && batches.length === 0 ? (
          <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-500">
            Loading batch history…
          </p>
        ) : batches.length === 0 ? (
          <p className="rounded-xl border border-slate-200 bg-white p-5 text-sm text-slate-500">
            No priority-event batches have been applied.
          </p>
        ) : (
          <div className="space-y-3">
            {batches.map((batch) => (
              <HistoryCard
                key={batch.batch_id}
                batch={batch}
                resources={resources}
                usersById={usersById}
                onUndo={setUndoConfirmation}
                undoing={undoingBatchId === String(batch.batch_id)}
              />
            ))}
          </div>
        )}
      </section>

      {applyConfirmationOpen ? (
        <PriorityEventModal
          title="Apply this priority event?"
          onClose={() => setApplyConfirmationOpen(false)}
          footer={
            <>
              <button
                type="button"
                onClick={() => setApplyConfirmationOpen(false)}
                disabled={applying}
                className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50">
                Go back
              </button>
              <button
                type="button"
                onClick={applyEvent}
                disabled={!canApply || applying}
                className="inline-flex items-center gap-2 rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 disabled:opacity-50">
                {applying ? <LoaderCircle size={15} className="animate-spin" /> : null}
                Confirm apply
              </button>
            </>
          }>
          <p>
            Review the planned impact before saving. Applying creates one batch,
            reserves the priority event, relocates eligible bookings, and notifies
            requesters. Unplaced bookings will not be cancelled.
          </p>
          {plan ? (
            <dl className="mt-4 grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-3 text-sm">
              {Object.entries(getPriorityEventCounts(plan)).map(([key, count]) => (
                <div key={key}>
                  <dt className="capitalize text-slate-500">{key.replaceAll("_", " ")}</dt>
                  <dd className="font-semibold text-slate-900">{count}</dd>
                </div>
              ))}
            </dl>
          ) : null}
          <p className="mt-3 text-xs text-slate-500">
            All placements are revalidated on the server. If availability changed,
            the operation will save nothing and return a refreshed plan.
          </p>
        </PriorityEventModal>
      ) : null}

      {undoConfirmation ? (
        <PriorityEventModal
          title={
            undoConfirmation.status === "partially_undone"
              ? "Undo the remaining bookings?"
              : "Undo this priority-event batch?"
          }
          onClose={() => setUndoConfirmation(null)}
          footer={
            <>
              <button
                type="button"
                onClick={() => setUndoConfirmation(null)}
                disabled={Boolean(undoingBatchId)}
                className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-50">
                Cancel
              </button>
              <button
                type="button"
                onClick={() => undoBatch(undoConfirmation.batch_id)}
                disabled={Boolean(undoingBatchId)}
                className="inline-flex items-center gap-2 rounded-lg bg-rose-700 px-4 py-2 text-sm font-semibold text-white hover:bg-rose-800 disabled:opacity-50">
                {undoingBatchId ? (
                  <LoaderCircle size={15} className="animate-spin" />
                ) : (
                  <RotateCcw size={15} />
                )}
                Undo batch
              </button>
            </>
          }>
          <p>
            The system will restore the affected bookings to their original
            resources and times, and release the priority-event reservation. If an
            original slot is occupied, nothing will be partially undone; you can
            then choose to restore only the available bookings.
          </p>
          <p className="mt-3 font-medium text-slate-800">
            {undoConfirmation.reason}
          </p>
        </PriorityEventModal>
      ) : null}
    </main>
  );
}
