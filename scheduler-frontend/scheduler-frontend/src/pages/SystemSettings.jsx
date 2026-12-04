import { useEffect, useState } from "react";
import {
  AlertCircle,
  Bell,
  CheckCircle,
  Clock3,
  Save,
  ShieldCheck,
} from "lucide-react";
import * as api from "../api/endpoints";
import { useAuth } from "../context/AuthContext";
import {
  filterPriorityCategoriesByType,
  getChangedPriorityCategories,
  isPriorityCategoryFallback,
  isPriorityTierValid,
  restorePriorityCategories,
} from "../utils/priorityTiers";

const REMINDER_OPTIONS = [
  { days: 1, title: "1 day before" },
  { days: 3, title: "3 days before" },
  { days: 5, title: "5 days before" },
];

export default function SystemSettings() {
  const { user } = useAuth();
  const [daysBefore, setDaysBefore] = useState(1);
  const [savedDaysBefore, setSavedDaysBefore] = useState(1);
  const [smsEnabled, setSmsEnabled] = useState(false);
  const [savedSmsEnabled, setSavedSmsEnabled] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [decisionWindowSeconds, setDecisionWindowSeconds] = useState("30");
  const [savedDecisionWindowSeconds, setSavedDecisionWindowSeconds] = useState("30");
  const [decisionWindowLoading, setDecisionWindowLoading] = useState(false);
  const [decisionWindowSaving, setDecisionWindowSaving] = useState(false);
  const [decisionWindowError, setDecisionWindowError] = useState("");
  const [decisionWindowSuccess, setDecisionWindowSuccess] = useState("");
  const [priorityCategories, setPriorityCategories] = useState([]);
  const [priorityLoading, setPriorityLoading] = useState(false);
  const [priorityError, setPriorityError] = useState("");
  const [prioritySuccess, setPrioritySuccess] = useState("");
  const [savedPriorityCategories, setSavedPriorityCategories] = useState([]);
  const [activePriorityCategoryType, setActivePriorityCategoryType] =
    useState("facility");
  const [savingPriorityCategories, setSavingPriorityCategories] = useState(false);
  const changedPriorityCategories = getChangedPriorityCategories(
    priorityCategories,
    savedPriorityCategories,
  );
  const hasUnsavedPriorityChanges = changedPriorityCategories.length > 0;
  const priorityTiersAreValid = priorityCategories.every(
    isPriorityTierValid,
  );

  useEffect(() => {
    if (user?.role !== "admin") {
      setLoading(false);
      return undefined;
    }

    setLoading(true);
    let active = true;

    api.fetchBookingReminderSettings()
      .then(({ data }) => {
        if (active) {
          setDaysBefore(data.days_before);
          setSavedDaysBefore(data.days_before);
          setSmsEnabled(Boolean(data.sms_enabled));
          setSavedSmsEnabled(Boolean(data.sms_enabled));
        }
      })
      .catch((requestError) => {
        if (active) {
          setError(
            requestError.response?.data?.message ||
              "Could not load booking reminder settings.",
          );
        }
      })
      .finally(() => {
        if (active) setLoading(false);
      });

    return () => {
      active = false;
    };
  }, [user?.role]);

  useEffect(() => {
    if (user?.role !== "admin") return undefined;
    let active = true;
    setDecisionWindowLoading(true);
    api.fetchBookingDecisionWindow()
      .then(({ data }) => {
        if (active) {
          setDecisionWindowSeconds(String(data.seconds));
          setSavedDecisionWindowSeconds(String(data.seconds));
        }
      })
      .catch((requestError) => {
        if (active) {
          setDecisionWindowError(
            requestError.response?.data?.message ||
              "Could not load the booking decision window.",
          );
        }
      })
      .finally(() => {
        if (active) setDecisionWindowLoading(false);
      });
    return () => {
      active = false;
    };
  }, [user?.role]);

  useEffect(() => {
    if (user?.role !== "admin") return undefined;
    let active = true;
    setPriorityLoading(true);
    api.fetchAdminPriorityCategories()
      .then((categoriesResponse) => {
        if (!active) return;
        const categories = Array.isArray(categoriesResponse.data)
          ? categoriesResponse.data
          : [];
        setPriorityCategories(categories);
        setSavedPriorityCategories(restorePriorityCategories(categories));
      })
      .catch((requestError) => {
        if (active) {
          setPriorityError(
            requestError.response?.data?.message ||
              "Could not load priority categories.",
          );
        }
      })
      .finally(() => {
        if (active) setPriorityLoading(false);
      });
    return () => {
      active = false;
    };
  }, [user?.role]);

  useEffect(() => {
    if (!hasUnsavedPriorityChanges) return undefined;

    const warnBeforeUnload = (event) => {
      event.preventDefault();
      event.returnValue = "";
    };
    const warnBeforeRouteNavigation = (event) => {
      if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey ||
        !(event.target instanceof Element)
      ) {
        return;
      }

      const link = event.target.closest("a[href]");
      if (!link || link.target === "_blank" || link.hasAttribute("download")) {
        return;
      }

      const destination = new URL(link.href, window.location.href);
      if (
        destination.origin !== window.location.origin ||
        destination.href === window.location.href
      ) {
        return;
      }

      if (
        !window.confirm(
          "You have unsaved tier changes. Leave without saving?",
        )
      ) {
        event.preventDefault();
      }
    };

    window.addEventListener("beforeunload", warnBeforeUnload);
    document.addEventListener("click", warnBeforeRouteNavigation, true);
    return () => {
      window.removeEventListener("beforeunload", warnBeforeUnload);
      document.removeEventListener("click", warnBeforeRouteNavigation, true);
    };
  }, [hasUnsavedPriorityChanges]);

  const updateCategoryTier = (categoryId, value) => {
    setPriorityCategories((current) =>
      current.map((category) =>
        category.id === categoryId
          ? { ...category, tier: Number(value) }
          : category,
      ),
    );
    setPrioritySuccess("");
  };

  const saveCategoryTiers = async () => {
    if (
      changedPriorityCategories.length === 0 ||
      !priorityTiersAreValid ||
      !window.confirm(
        "Changing a tier affects who wins future conflicts.",
      )
    ) {
      return;
    }

    setSavingPriorityCategories(true);
    setPriorityError("");
    setPrioritySuccess("");
    try {
      const categories = changedPriorityCategories.map((category) => ({
        id: category.id,
        tier: Number(category.tier),
      }));
      const { data } = await api.updatePriorityCategories(categories);
      const updatedById = new Map(data.map((category) => [category.id, category]));
      setPriorityCategories((current) =>
        current.map((category) => updatedById.get(category.id) ?? category),
      );
      setSavedPriorityCategories((current) =>
        current.map((category) => updatedById.get(category.id) ?? category),
      );
      setPrioritySuccess(
        `${data.length} category tiers updated.`,
      );
    } catch (requestError) {
      setPriorityError(
        requestError.response?.data?.message ||
          "Could not save category tiers.",
      );
    } finally {
      setSavingPriorityCategories(false);
    }
  };

  const saveSettings = async () => {
    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const { data } = await api.updateBookingReminderSettings(daysBefore, smsEnabled);
      setDaysBefore(data.days_before);
      setSavedDaysBefore(data.days_before);
      setSmsEnabled(Boolean(data.sms_enabled));
      setSavedSmsEnabled(Boolean(data.sms_enabled));
      setSuccess("Reminder setting saved.");
    } catch (requestError) {
      setError(
        requestError.response?.data?.message ||
          "Could not save the reminder setting. Please try again.",
      );
    } finally {
      setSaving(false);
    }
  };

  const saveDecisionWindow = async () => {
    setDecisionWindowSaving(true);
    setDecisionWindowError("");
    setDecisionWindowSuccess("");
    try {
      const { data } = await api.updateBookingDecisionWindow(
        Number(decisionWindowSeconds),
      );
      setDecisionWindowSeconds(String(data.seconds));
      setSavedDecisionWindowSeconds(String(data.seconds));
      setDecisionWindowSuccess("Decision window saved.");
    } catch (requestError) {
      setDecisionWindowError(
        requestError.response?.data?.message ||
          "Could not save the decision window.",
      );
    } finally {
      setDecisionWindowSaving(false);
    }
  };

  if (user?.role !== "admin") {
    return (
      <section className="mx-auto max-w-3xl rounded-xl border border-red-200 bg-white p-6 text-red-700">
        You do not have permission to change system settings.
      </section>
    );
  }

  return (
    <section
      className={`mx-auto max-w-5xl space-y-6 ${
        hasUnsavedPriorityChanges ? "pb-24" : ""
      }`}
    >
      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <div className="flex items-start gap-4">
          <div className="rounded-xl bg-brand-light p-3 text-brand-dark">
            <Bell size={22} />
          </div>
          <div>
            <h2 className="text-lg font-semibold text-slate-900">
              Booking reminders
            </h2>
            <p className="mt-1 text-sm leading-6 text-slate-600">
              Choose how early to email a reminder for confirmed bookings. This
              setting applies across the system.
            </p>
          </div>
        </div>

        <div className="mt-6 grid gap-3 sm:grid-cols-3">
          {REMINDER_OPTIONS.map((option) => (
            <button
              key={option.days}
              type="button"
              disabled={loading || saving}
              onClick={() => {
                setDaysBefore(option.days);
                setError("");
                setSuccess("");
              }}
              aria-pressed={daysBefore === option.days}
              className={`rounded-xl border p-4 text-left transition ${
                daysBefore === option.days
                  ? "border-brand bg-brand-light text-brand-dark ring-2 ring-brand/20"
                  : "border-slate-200 bg-white text-slate-700 hover:border-slate-300"
              } disabled:cursor-not-allowed disabled:opacity-60`}
            >
              <span className="block font-semibold">{option.title}</span>
              <span className="mt-1 block text-xs text-slate-500">
                Before the booking starts
              </span>
            </button>
          ))}
        </div>

        <div className="mt-5 flex items-start gap-3 rounded-lg bg-slate-50 p-4 text-sm text-slate-600">
          <Clock3 size={18} className="mt-0.5 shrink-0 text-slate-500" />
          <p>
            Reminder emails are sent at <strong>9:00 AM Philippine time</strong>.
            Only confirmed bookings with a valid email address are included.
          </p>
        </div>

        <label className="mt-5 flex cursor-pointer items-start gap-3 rounded-xl border border-slate-200 p-4">
          <input
            type="checkbox"
            checked={smsEnabled}
            disabled={loading || saving}
            onChange={(event) => {
              setSmsEnabled(event.target.checked);
              setError("");
              setSuccess("");
            }}
            className="mt-1 h-4 w-4 accent-blue-600"
          />
          <span>
            <span className="block text-sm font-semibold text-slate-800">
              Also send SMS reminders through Brevo
            </span>
            <span className="mt-1 block text-xs leading-5 text-slate-500">
              Email reminders stay on. SMS requires Brevo SMS credits, a configured sender name,
              and a valid Philippine mobile number on the booking. SMS charges may apply.
            </span>
          </span>
        </label>

        {error && (
          <p role="alert" className="mt-4 flex items-start gap-2 text-sm text-red-700">
            <AlertCircle size={18} className="mt-0.5 shrink-0" />
            {error}
          </p>
        )}
        {success && (
          <p role="status" className="mt-4 flex items-center gap-2 text-sm text-green-700">
            <CheckCircle size={18} />
            {success}
          </p>
        )}

        <div className="mt-6 flex justify-end">
          <button
            type="button"
            onClick={saveSettings}
            disabled={
              loading ||
              saving ||
              (daysBefore === savedDaysBefore && smsEnabled === savedSmsEnabled)
            }
            className="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2.5 text-sm font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
          >
            <Save size={16} />
            {saving ? "Saving..." : "Save reminder setting"}
          </button>
        </div>
      </div>
      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <div className="flex items-start gap-4">
          <div className="rounded-xl bg-amber-50 p-3 text-amber-700">
            <Clock3 size={22} />
          </div>
          <div>
            <h2 className="text-lg font-semibold text-slate-900">
              Decision window
            </h2>
            <p className="mt-1 text-sm leading-6 text-slate-600">
              Overlapping requests wait for this many seconds before the system
              compares their purpose-category tiers. Use 0 for instant,
              first-come-first-served confirmation.
            </p>
          </div>
        </div>
        <div className="mt-5 flex flex-wrap items-end gap-3">
          <label className="block">
            <span className="mb-1 block text-sm font-medium text-slate-700">
              Seconds (0–300)
            </span>
            <input
              type="number"
              min="0"
              max="300"
              step="1"
              value={decisionWindowSeconds}
              disabled={decisionWindowLoading || decisionWindowSaving}
              onChange={(event) => {
                setDecisionWindowSeconds(event.target.value);
                setDecisionWindowError("");
                setDecisionWindowSuccess("");
              }}
              className="w-40 rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
            />
          </label>
          <button
            type="button"
            onClick={saveDecisionWindow}
            disabled={
              decisionWindowLoading ||
              decisionWindowSaving ||
              !/^\d+$/.test(decisionWindowSeconds) ||
              Number(decisionWindowSeconds) > 300 ||
              decisionWindowSeconds === savedDecisionWindowSeconds
            }
            className="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2.5 text-sm font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
          >
            <Save size={16} />
            {decisionWindowSaving ? "Saving..." : "Save decision window"}
          </button>
        </div>
        {decisionWindowError && (
          <p role="alert" className="mt-4 flex items-start gap-2 text-sm text-red-700">
            <AlertCircle size={18} className="mt-0.5 shrink-0" />
            {decisionWindowError}
          </p>
        )}
        {decisionWindowSuccess && (
          <p role="status" className="mt-4 flex items-center gap-2 text-sm text-green-700">
            <CheckCircle size={18} />
            {decisionWindowSuccess}
          </p>
        )}
      </div>
      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <div className="flex items-start gap-4">
          <div className="rounded-xl bg-violet-50 p-3 text-violet-700">
            <ShieldCheck size={22} />
          </div>
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-violet-700">
              Priority settings
            </p>
            <h2 className="text-lg font-semibold text-slate-900">
              Purpose category priorities
            </h2>
            <p className="mt-1 text-sm leading-6 text-slate-600">
              Higher tiers win conflicts. Changes apply to future bookings only.
            </p>
          </div>
        </div>

        {priorityError && (
          <p role="alert" className="mt-4 flex items-start gap-2 text-sm text-red-700">
            <AlertCircle size={18} className="mt-0.5 shrink-0" />
            {priorityError}
          </p>
        )}
        {prioritySuccess && (
          <p role="status" className="mt-4 flex items-center gap-2 text-sm text-green-700">
            <CheckCircle size={18} />
            {prioritySuccess}
          </p>
        )}
        {priorityLoading ? (
          <p className="mt-5 text-sm text-slate-500">Loading priority settings…</p>
        ) : (
          <div className="mt-5">
            <div
              role="tablist"
              aria-label="Priority category type"
              className="flex border-b border-slate-200"
            >
              {[
                { type: "facility", label: "Facility categories" },
                { type: "vehicle", label: "Vehicle categories" },
              ].map(({ type, label }) => {
                const count = filterPriorityCategoriesByType(
                  priorityCategories,
                  type,
                ).length;

                return (
                  <button
                    key={type}
                    type="button"
                    role="tab"
                    id={`priority-${type}-tab`}
                    aria-selected={activePriorityCategoryType === type}
                    aria-controls="priority-category-panel"
                    onClick={() => setActivePriorityCategoryType(type)}
                    className={`-mb-px border-b-2 px-4 py-3 text-sm font-semibold transition ${
                      activePriorityCategoryType === type
                        ? "border-brand text-brand-dark"
                        : "border-transparent text-slate-500 hover:text-slate-700"
                    }`}
                  >
                    {label}{" "}
                    <span className="ml-1 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600">
                      {count}
                    </span>
                  </button>
                );
              })}
            </div>

            <div
              id="priority-category-panel"
              role="tabpanel"
              aria-labelledby={`priority-${activePriorityCategoryType}-tab`}
              className="mt-4 overflow-x-auto"
            >
              {filterPriorityCategoriesByType(
                priorityCategories,
                activePriorityCategoryType,
              ).length === 0 ? (
                <p className="py-5 text-sm text-slate-500">
                  No {activePriorityCategoryType} categories are configured.
                </p>
              ) : (
                <table className="w-full min-w-[520px] border-collapse text-left">
                  <thead>
                    <tr className="border-b border-slate-200 text-xs font-semibold uppercase tracking-wide text-slate-500">
                      <th scope="col" className="px-3 py-2">
                        Category
                      </th>
                      <th scope="col" className="px-3 py-2 text-center">
                        Tier
                      </th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {filterPriorityCategoriesByType(
                      priorityCategories,
                      activePriorityCategoryType,
                    ).map((category) => {
                      const isEdited = changedPriorityCategories.some(
                        (changedCategory) => changedCategory.id === category.id,
                      );

                      return (
                        <tr
                          key={category.id}
                          className={
                            isEdited ? "bg-amber-50/70" : "bg-white"
                          }
                        >
                          <th scope="row" className="max-w-[280px] px-3 py-2.5 text-left">
                            <div className="flex items-center gap-2">
                              <span className="text-sm font-semibold text-slate-800">
                                {category.name}
                              </span>
                            </div>
                            <p
                              className="mt-0.5 truncate text-xs font-normal text-slate-500"
                              title={category.description}
                            >
                              {category.description}
                            </p>
                          </th>
                          <td className="px-3 py-2 text-center">
                            <select
                              value={category.tier}
                              disabled={isPriorityCategoryFallback(category)}
                              aria-label={`${category.name} tier`}
                              aria-invalid={!isPriorityTierValid(category)}
                              onChange={(event) =>
                                updateCategoryTier(category.id, event.target.value)
                              }
                              className="rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-800 outline-none focus:border-brand focus:ring-1 focus:ring-brand disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-500"
                            >
                              {[1, 2, 3, 4].map((tier) => (
                                <option key={tier} value={tier}>
                                  Tier {tier}
                                </option>
                              ))}
                            </select>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              )}
            </div>
          </div>
        )}
      </div>

      {hasUnsavedPriorityChanges && (
        <div className="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 px-4 py-3 shadow-[0_-8px_20px_-16px_rgba(15,23,42,0.5)] backdrop-blur">
          <div className="mx-auto flex max-w-5xl items-center justify-between gap-4">
            <p className="text-sm font-medium text-slate-700">
              {changedPriorityCategories.length}{" "}
              {changedPriorityCategories.length === 1
                ? "category changed"
                : "categories changed"}
            </p>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => {
                  setPriorityCategories(
                    restorePriorityCategories(savedPriorityCategories),
                  );
                  setPriorityError("");
                  setPrioritySuccess("");
                }}
                disabled={savingPriorityCategories}
                className="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
              >
                Discard
              </button>
              <button
                type="button"
                onClick={saveCategoryTiers}
                disabled={
                  savingPriorityCategories ||
                  !priorityTiersAreValid ||
                  changedPriorityCategories.length === 0
                }
                className="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50"
              >
                <Save size={16} />
                {savingPriorityCategories
                  ? "Saving..."
                  : `Save changes (${changedPriorityCategories.length})`}
              </button>
            </div>
          </div>
        </div>
      )}

    </section>
  );
}
