import { useEffect, useState } from "react";
import {
  AlertCircle,
  Bell,
  CheckCircle,
  Clock3,
  Download,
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
  const [priorityReviews, setPriorityReviews] = useState({ documents: [], flags: [] });
  const [priorityLoading, setPriorityLoading] = useState(false);
  const [priorityError, setPriorityError] = useState("");
  const [prioritySuccess, setPrioritySuccess] = useState("");
  const [savingCategoryId, setSavingCategoryId] = useState(null);
  const [reviewingBookingId, setReviewingBookingId] = useState(null);
  const [clearingFlagId, setClearingFlagId] = useState(null);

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
    Promise.all([
      api.fetchAdminPriorityCategories(),
      api.fetchPriorityReviews(),
    ])
      .then(([categoriesResponse, reviewsResponse]) => {
        if (!active) return;
        setPriorityCategories(
          Array.isArray(categoriesResponse.data) ? categoriesResponse.data : [],
        );
        setPriorityReviews(
          reviewsResponse.data || { documents: [], flags: [] },
        );
      })
      .catch((requestError) => {
        if (active) {
          setPriorityError(
            requestError.response?.data?.message ||
              "Could not load priority settings and review requests.",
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

  const refreshPriorityReviews = async () => {
    const { data } = await api.fetchPriorityReviews();
    setPriorityReviews(data || { documents: [], flags: [] });
  };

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

  const downloadPriorityDocument = async (bookingId) => {
    setPriorityError("");
    try {
      const { data: file } = await api.fetchPriorityDocument(bookingId);
      const url = window.URL.createObjectURL(file);
      const link = document.createElement("a");
      const extension = file.type === "application/pdf"
        ? "pdf"
        : file.type === "image/png"
          ? "png"
          : "jpg";
      link.href = url;
      link.download = `booking-${bookingId}-supporting-document.${extension}`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.URL.revokeObjectURL(url);
    } catch (requestError) {
      setPriorityError(
        requestError.response?.data?.message ||
          "Could not download the supporting document.",
      );
    }
  };

  const reviewDocument = async (bookingId, decision) => {
    setReviewingBookingId(bookingId);
    setPriorityError("");
    setPrioritySuccess("");
    try {
      const { data } = await api.reviewPriorityDocument(bookingId, decision);
      await refreshPriorityReviews();
      setPrioritySuccess(data.message);
    } catch (requestError) {
      setPriorityError(
        requestError.response?.data?.message ||
          "Could not update the document review.",
      );
    } finally {
      setReviewingBookingId(null);
    }
  };

  const clearReviewFlag = async (flagId) => {
    setClearingFlagId(flagId);
    setPriorityError("");
    setPrioritySuccess("");
    try {
      await api.clearPriorityReviewFlag(flagId);
      await refreshPriorityReviews();
      setPrioritySuccess("Priority review flag cleared.");
    } catch (requestError) {
      setPriorityError(
        requestError.response?.data?.message ||
          "Could not clear the priority review flag.",
      );
    } finally {
      setClearingFlagId(null);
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

      <div className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm sm:p-8">
        <div className="flex items-start gap-4">
          <div className="rounded-xl bg-amber-50 p-3 text-amber-700">
            <Clock3 size={22} />
          </div>
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-amber-700">
              Verification queue
            </p>
            <h2 className="text-lg font-semibold text-slate-900">
              Supporting documents and review flags
            </h2>
          </div>
        </div>

        {!priorityLoading && priorityReviews.documents.length === 0 && (
          <p className="mt-5 rounded-lg bg-slate-50 p-4 text-sm text-slate-500">
            No supporting documents are waiting for review.
          </p>
        )}
        <div className="mt-4 space-y-3">
          {priorityReviews.documents.map((item) => (
            <article key={item.id} className="rounded-xl border border-slate-200 p-4">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <h3 className="text-sm font-semibold text-slate-800">
                    Booking #{item.id} · {item.category}
                  </h3>
                  <p className="mt-1 text-xs text-slate-600">
                    {item.user_name} · {item.resource} · {item.start_date} to {item.end_date}
                  </p>
                  <p className="mt-1 text-xs text-slate-500">
                    Status: {item.document_status}
                    {item.document_due_at ? ` · Verification deadline: ${item.document_due_at}` : ""}
                  </p>
                </div>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    onClick={() => downloadPriorityDocument(item.id)}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                  >
                    <Download size={14} /> Document
                  </button>
                  {item.can_verify && (
                    <>
                      <button
                        type="button"
                        disabled={reviewingBookingId === item.id}
                        onClick={() => reviewDocument(item.id, "verified")}
                        className="rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                      >
                        Verify
                      </button>
                      <button
                        type="button"
                        disabled={reviewingBookingId === item.id}
                        onClick={() => reviewDocument(item.id, "rejected")}
                        className="rounded-lg bg-rose-600 px-3 py-2 text-xs font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
                      >
                        Reject
                      </button>
                    </>
                  )}
                </div>
              </div>
            </article>
          ))}
        </div>
        {priorityReviews.flags.length > 0 && (
          <div className="mt-6 border-t border-slate-100 pt-5">
            <h3 className="text-sm font-semibold text-slate-800">
              Users flagged for repeated unverified high-tier selections
            </h3>
            <div className="mt-3 space-y-2">
              {priorityReviews.flags.map((flag) => (
                <div
                  key={flag.id}
                  className="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-amber-50 p-3"
                >
                  <p className="text-xs text-slate-700">
                    <span className="font-semibold">{flag.user_name}</span>
                    {" · "}{flag.failure_count} missing/rejected documents in the review window
                  </p>
                  <button
                    type="button"
                    disabled={clearingFlagId === flag.id}
                    onClick={() => clearReviewFlag(flag.id)}
                    className="rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-semibold text-amber-800 hover:bg-amber-100 disabled:opacity-50"
                  >
                    {clearingFlagId === flag.id ? "Clearing…" : "Clear flag"}
                  </button>
                </div>
              ))}
            </div>
          </div>
        )}
      </div>
    </section>
  );
}
