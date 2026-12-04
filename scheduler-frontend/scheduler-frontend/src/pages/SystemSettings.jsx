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
  const [priorityCategories, setPriorityCategories] = useState([]);
  const [priorityLoading, setPriorityLoading] = useState(false);
  const [priorityError, setPriorityError] = useState("");
  const [prioritySuccess, setPrioritySuccess] = useState("");
  const [savingCategoryId, setSavingCategoryId] = useState(null);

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
    setPriorityLoading(true);
    api.fetchAdminPriorityCategories()
      .then((categoriesResponse) => {
        if (!active) return;
        setPriorityCategories(
          Array.isArray(categoriesResponse.data) ? categoriesResponse.data : [],
        );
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

  const updateCategoryScore = (categoryId, field, value) => {
    setPriorityCategories((current) =>
      current.map((category) =>
        category.id === categoryId
          ? { ...category, [field]: value === "" ? "" : Number(value) }
          : category,
      ),
    );
    setPrioritySuccess("");
  };

  const saveCategoryScores = async (category) => {
    setSavingCategoryId(category.id);
    setPriorityError("");
    setPrioritySuccess("");
    try {
      const { data } = await api.updatePriorityCategory(category.id, {
        safety_score: Number(category.safety_score),
        mandated_score: Number(category.mandated_score),
        time_sensitivity_score: Number(category.time_sensitivity_score),
        people_affected_score: Number(category.people_affected_score),
      });
      setPriorityCategories((current) =>
        current.map((item) => (item.id === data.id ? data : item)),
      );
      setPrioritySuccess(`${category.name} rubric saved; booking scores recalculated.`);
    } catch (requestError) {
      setPriorityError(
        requestError.response?.data?.message ||
          `Could not save the ${category.name} rubric.`,
      );
    } finally {
      setSavingCategoryId(null);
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

  if (user?.role !== "admin") {
    return (
      <section className="mx-auto max-w-3xl rounded-xl border border-red-200 bg-white p-6 text-red-700">
        You do not have permission to change reminder settings.
      </section>
    );
  }

  return (
    <section className="mx-auto max-w-5xl space-y-6">
      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <div className="flex items-start gap-4">
          <div className="rounded-xl bg-brand-light p-3 text-brand-dark">
            <Bell size={22} />
          </div>
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-brand-dark">
              Reminder
            </p>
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
          <div className="rounded-xl bg-violet-50 p-3 text-violet-700">
            <ShieldCheck size={22} />
          </div>
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-violet-700">
              Booking priority
            </p>
            <h2 className="text-lg font-semibold text-slate-900">
              Category scoring rubric
            </h2>
            <p className="mt-1 text-sm leading-6 text-slate-600">
              Each category score is the sum of four rubric values (0–5). Changes recalculate booking scores. Required-document categories remain at regular priority until verified.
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
          <div className="mt-5 space-y-4">
            {[
              { type: "facility", label: "Facility" },
              { type: "vehicle", label: "Vehicle" },
            ].map(({ type, label }) => {
              const categories = priorityCategories.filter(
                (category) => category.applies_to === type,
              );

              return (
                <section
                  key={type}
                  aria-labelledby={`priority-${type}-categories`}
                >
                  <h3
                    id={`priority-${type}-categories`}
                    className="text-sm font-semibold text-slate-800"
                  >
                    {label} categories
                  </h3>
                  {categories.length === 0 ? (
                    <p className="mt-2 text-sm text-slate-500">
                      No {label.toLowerCase()} categories are configured.
                    </p>
                  ) : (
                    <div className="mt-3 space-y-4">
                      {categories.map((category) => (
                        <div
                          key={category.id}
                          className="rounded-xl border border-slate-200 p-4"
                        >
                          <div className="mb-3 flex flex-wrap items-start justify-between gap-3">
                            <div>
                              <h4 className="text-sm font-semibold text-slate-800">
                                Tier {category.tier}: {category.name}
                              </h4>
                              <p className="mt-1 text-xs text-slate-500">
                                {category.description}
                              </p>
                            </div>
                            <span className="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">
                              Total: {category.weight}
                            </span>
                          </div>
                          <div className="grid gap-3 sm:grid-cols-4">
                            {[
                              ["safety_score", "Safety"],
                              ["mandated_score", "Mandated"],
                              ["time_sensitivity_score", "Time sensitivity"],
                              ["people_affected_score", "People affected"],
                            ].map(([field, fieldLabel]) => (
                              <label
                                key={field}
                                className="text-xs font-medium text-slate-600"
                              >
                                {fieldLabel}
                                <input
                                  type="number"
                                  min="0"
                                  max="5"
                                  value={category[field]}
                                  onChange={(event) =>
                                    updateCategoryScore(
                                      category.id,
                                      field,
                                      event.target.value,
                                    )
                                  }
                                  className="mt-1 block w-full rounded-md border border-slate-300 px-2.5 py-2 text-sm text-slate-800 outline-none focus:border-brand"
                                />
                              </label>
                            ))}
                          </div>
                          <div className="mt-3 flex justify-end">
                            <button
                              type="button"
                              disabled={savingCategoryId === category.id}
                              onClick={() => saveCategoryScores(category)}
                              className="inline-flex items-center gap-2 rounded-lg bg-brand px-3 py-2 text-xs font-semibold text-white hover:opacity-90 disabled:opacity-50"
                            >
                              <Save size={14} />
                              {savingCategoryId === category.id
                                ? "Saving…"
                                : "Save rubric"}
                            </button>
                          </div>
                        </div>
                      ))}
                    </div>
                  )}
                </section>
              );
            })}
          </div>
        )}
      </div>

    </section>
  );
}
