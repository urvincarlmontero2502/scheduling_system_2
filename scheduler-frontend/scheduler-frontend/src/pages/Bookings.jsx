import { useEffect, useState } from "react";
import { useSearchParams, useNavigate } from "react-router-dom";
import { isSpecialEvent } from "../utils/specialEvents";
import { useAuth } from "../context/AuthContext";
import { useToast } from "../components/Toast";
import { useCachedData } from "../hooks/useCachedData";
import { useTabUrlSync, useViewModeUrlSync } from "../hooks/useTabUrlSync";
import { writeCache, invalidateCache, CACHE_KEYS } from "../utils/cache";
import BookingDetailModal from "../components/BookingDetailModal";
import {
  Check,
  X,
  Building2,
  Phone,
  FileText,
  MapPin,
  Calendar,
  Clock,
  User,
  Search,
  LayoutGrid,
  Table2,
  ImageIcon,
  Loader2,
  ClipboardList,
  History,
} from "lucide-react";
import * as api from "../api/endpoints";
import BookingHistory from "./BookingHistory";
import {
  calculateBookingHourlyEstimate,
  calculateDailyBookingEstimate,
  formatRentalDuration,
  formatResourcePrice,
} from "../utils/resourcePricing";
import {
  getBookingResourceIds,
  getBookingResourceNames,
} from "../utils/bookingResources";
import {
  DEFAULT_BOOKINGS_TAB,
  formatDisplacementDate,
  getBookingEmptyMessage,
  getBookingWorkflowStats,
  isDisplacedBooking,
  shouldShowNeedsAttentionBanner,
  sortConfirmedBookingsUpcomingFirst,
} from "../utils/bookingWorkflow";
import {
  formatBookingConflictDetails,
  formatBookingConflictSuggestions,
} from "../utils/bookingConflicts";
import StatusBadge from "../components/StatusBadge";
import {
  SkeletonBookingCard,
  SkeletonBookingTableRow,
} from "../components/Skeleton";

function getBookingResourceImages(booking, resources = []) {
  const availableResources = Array.isArray(resources) ? resources : [];
  const vehicles = Array.isArray(booking.vehicles) ? booking.vehicles : [];
  const bookingResourceNames = getBookingResourceNames(booking);
  const resourceValue =
    typeof booking.resource === "object" ? booking.resource : null;
  const items = vehicles.length
    ? vehicles
    : [
        {
          resource_id: booking.resource_id,
          name:
            resourceValue?.name ||
            resourceValue?.resource_name ||
            booking.resource ||
            booking.resource_name ||
            booking.item_name,
          image_url:
            resourceValue?.image_url ||
            resourceValue?.image ||
            booking.resource_image ||
            booking.facility?.image_url ||
            booking.vehicle?.image_url ||
            booking.image_url,
        },
      ];

  return items.map((item, index) => {
    const itemValue =
      typeof item.resource === "object" ? item.resource : null;
    const resourceId = item.resource_id ?? item.id ?? itemValue?.resource_id;
    const name =
      item.name ||
      item.resource_name ||
      itemValue?.name ||
      itemValue?.resource_name ||
      (typeof item.resource === "string" ? item.resource : "") ||
      bookingResourceNames[index] ||
      `Resource ${index + 1}`;
    const match =
      (resourceId != null &&
        availableResources.find(
          (resource) =>
            String(resource.resource_id ?? resource.id) === String(resourceId),
        )) ||
      availableResources.find((resource) => {
        const resourceName =
          resource.name || resource.resource_name || resource.item_name || "";
        return resourceName.toLowerCase() === name.toLowerCase();
      });

    return {
      id: resourceId ?? name,
      name,
      image:
        item.image_url ||
        item.image ||
        item.photo_url ||
        item.photo ||
        itemValue?.image_url ||
        itemValue?.image ||
        match?.image_url ||
        match?.image ||
        match?.photo_url ||
        match?.photo ||
        "",
    };
  });
}

// Console log for debugging
function logBookingDebug(booking) {
  console.log("Booking Card Payload:", booking);
}

function calculateVehicleBookingEstimate(booking) {
  const vehicles = Array.isArray(booking.vehicles) && booking.vehicles.length
    ? booking.vehicles
    : [{ price_per_hour: booking.price_per_hour }];
  const resourceNames = getBookingResourceNames(booking);
  const estimates = vehicles.map((vehicle) =>
    calculateBookingHourlyEstimate({
      ...booking,
      price_per_hour:
        vehicle.price_per_hour ??
        vehicle.pivot?.price_per_hour ??
        (String(vehicle.resource_id) === String(booking.resource_id)
          ? booking.price_per_hour
          : null),
    }),
  );
  const firstEstimate = estimates[0];
  if (!firstEstimate) return null;

  return {
    ...firstEstimate,
    total: estimates.every((estimate) => Number.isFinite(estimate?.total))
      ? estimates.reduce((total, estimate) => total + estimate.total, 0)
      : null,
    resourceEstimates: vehicles.map((vehicle, index) => ({
      name:
        vehicle.name ||
        vehicle.resource_name ||
        resourceNames[index] ||
        `Resource ${index + 1}`,
      total: estimates[index]?.total ?? null,
    })),
  };
}

function getSubmissionAccount(booking) {
  const account = booking?.submitted_by ?? booking?.user ?? null;
  const userId = account?.user_id ?? booking?.owner_user_id;

  return {
    name:
      account?.full_name ||
      account?.name ||
      (userId != null ? `User #${userId}` : "Account unavailable"),
    email: account?.email || booking?.owner_user_email || "",
  };
}

function calculateFacilityBookingEstimate(booking, resources = []) {
  const resourceId = booking?.resource_id ?? booking?.resource?.resource_id;
  const resourceName =
    booking?.resource_name ||
    booking?.resource?.name ||
    (typeof booking?.resource === "string" ? booking.resource : "") ||
    "";
  const resource = resources.find(
    (item) =>
      (resourceId != null &&
        String(item.resource_id ?? item.id) === String(resourceId)) ||
      (resourceName &&
        String(item.name || item.resource_name || "").toLowerCase() ===
          resourceName.toLowerCase()),
  );
  const resourceType = String(
    booking?.resource_type ||
      booking?.resource?.type ||
      booking?.type ||
      booking?.item_type ||
      resource?.type ||
      "",
  ).toLowerCase();
  if (resourceType !== "facility") return null;

  const dateRange = String(booking?.date || "").split(/\s+to\s+/i);
  const startDate = booking?.start_date || dateRange[0];
  const endDate = booking?.end_date || dateRange[1] || startDate;
  const dailyRate =
    booking?.price_per_day ??
    booking?.resource?.price_per_day ??
    resource?.price_per_day;

  return calculateDailyBookingEstimate(startDate, endDate, dailyRate);
}

async function fetchGlobalBookingStats() {
  const response = await api.fetchDashboardStats();
  return { data: [response.data] };
}

// Helper function to convert 24hr time (e.g., "17:00") to 12hr AM/PM format (e.g., "5:00 PM")
function formatTimeTo12Hour(timeStr) {
  if (!timeStr) return "";
  if (
    timeStr.toLowerCase().includes("am") ||
    timeStr.toLowerCase().includes("pm")
  ) {
    return timeStr;
  }
  const [hourStr, minuteStr] = timeStr.split(":");
  let hours = parseInt(hourStr, 10);
  if (isNaN(hours)) return timeStr;
  const minutes = minuteStr ? minuteStr.slice(0, 2) : "00";
  const ampm = hours >= 12 ? "PM" : "AM";
  hours = hours % 12;
  hours = hours ? hours : 12;
  return `${hours}:${minutes} ${ampm}`;
}

// Reject modal component
function RejectModal({ booking, onClose, onConfirm, isSubmitting }) {
  const [reason, setReason] = useState("");
  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div className="w-full max-w-md rounded-xl bg-white shadow-xl">
        <div className="border-b border-line px-5 py-4">
          <h2 className="text-[16px] font-semibold text-ink">Reject Booking</h2>
          <p className="text-[12px] text-steel mt-1">
            Booking #{booking?.id || booking?.booking_id} — {getBookingResourceNames(booking).join(", ")}
          </p>
        </div>
        <div className="p-5">
          <label className="block text-[12px] font-medium text-ink mb-1.5">
            Reason for Rejection <span className="text-red-500">*</span>
          </label>
          <textarea
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="e.g. Schedule conflict, resource unavailable, incomplete details..."
            className="w-full rounded-lg border border-line bg-white px-3 py-2.5 text-[13px] outline-none focus:border-rose-500 resize-none"
            rows={3}
            autoFocus
          />
        </div>
        <div className="flex justify-end gap-2 border-t border-line px-5 py-4">
          <button
            onClick={onClose}
            disabled={isSubmitting}
            className="px-4 py-2 text-[13px] font-medium text-steel hover:bg-paper rounded-lg border border-line"
          >
            Cancel
          </button>
          <button
            onClick={() => onConfirm(reason)}
            disabled={!reason.trim() || isSubmitting}
            className="flex items-center gap-1.5 px-4 py-2 text-[13px] font-medium rounded-lg bg-rose-600 text-white transition duration-150 hover:bg-rose-700 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
          >
            {isSubmitting ? (
              <>
                <Loader2 size={14} className="animate-spin" /> Rejecting...
              </>
            ) : (
              <>
                <X size={14} /> Reject Booking
              </>
            )}
          </button>
        </div>
      </div>
    </div>
  );
}

export default function Bookings() {
  const [section, setSection] = useTabUrlSync("section", "requests");
  const activeSection = section === "history" ? "history" : "requests";

  return (
    <div>
      <div
        role="tablist"
        aria-label="Booking sections"
        className="mb-5 flex w-full border-b border-slate-200"
      >
        <button
          id="booking-section-requests"
          type="button"
          role="tab"
          aria-selected={activeSection === "requests"}
          aria-controls="booking-section-panel"
          onClick={() => setSection("requests")}
          className={`inline-flex min-h-12 flex-1 items-center justify-center gap-2 border-b-2 px-4 py-3 text-sm font-semibold transition ${
            activeSection === "requests"
              ? "border-blue-600 text-blue-700"
              : "border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-800"
          }`}
        >
          <ClipboardList size={16} />
          Bookings
        </button>
        <button
          id="booking-section-history"
          type="button"
          role="tab"
          aria-selected={activeSection === "history"}
          aria-controls="booking-section-panel"
          onClick={() => setSection("history")}
          className={`inline-flex min-h-12 flex-1 items-center justify-center gap-2 border-b-2 px-4 py-3 text-sm font-semibold transition ${
            activeSection === "history"
              ? "border-blue-600 text-blue-700"
              : "border-transparent text-slate-600 hover:border-slate-300 hover:text-slate-800"
          }`}
        >
          <History size={16} />
          Booking History
        </button>
      </div>
      <div
        id="booking-section-panel"
        role="tabpanel"
        aria-labelledby={
          activeSection === "history"
            ? "booking-section-history"
            : "booking-section-requests"
        }
      >
        {activeSection === "history" ? <BookingHistory /> : <BookingRequests />}
      </div>
    </div>
  );
}

function BookingRequests() {
  const { user } = useAuth();
  const toast = useToast();
  const { data: bookings, loading: bookingsLoading, refetch: refetchBookings } = useCachedData("bookings", api.fetchBookings);
  const {
    data: calendarBookings,
    loading: calendarLoading,
  } = useCachedData(CACHE_KEYS.CALENDAR_BOOKINGS, api.fetchCalendarBookings);
  const loading = bookingsLoading || calendarLoading;
  const { data: resources } = useCachedData("resources", api.fetchResources);
  const { data: statsRecords, loading: statsLoading } = useCachedData(
    CACHE_KEYS.BOOKING_STATS,
    fetchGlobalBookingStats,
  );
  const bookingStats = statsRecords[0] || {};

  // URL-synchronized tab + view mode
  const [activeTab, setActiveTab] = useTabUrlSync("tab", DEFAULT_BOOKINGS_TAB);
  const [viewMode, setViewMode] = useViewModeUrlSync("card");
  const [search, setSearch] = useState("");
  const [approvedReferenceSearch, setApprovedReferenceSearch] = useState("");
  const [barangayFilter, setBarangayFilter] = useState("all");
  const [rejectModalOpen, setRejectModalOpen] = useState(false);
  const [rejectBooking, setRejectBooking] = useState(null);
  const [processingBooking, setProcessingBooking] = useState(null);
  const [selectedBooking, setSelectedBooking] = useState(null);
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const canModerate = user?.role === "admin";
  const canRemoveApproved = ["admin", "barangay_admin"].includes(user?.role);
  const canRemovePending = ["admin", "barangay_admin"].includes(user?.role);

  // Auto-open booking detail modal when arriving from a notification click
  useEffect(() => {
    const bookingIdParam = searchParams.get("bookingId")
    if (!bookingIdParam) return

    const findAndOpen = () => {
      const match = bookings.find(
        (b) => String(b.id || b.booking_id) === String(bookingIdParam)
      )
      if (match) {
        setSelectedBooking(match)
      }
    }

    if (bookings.length > 0) {
      findAndOpen()
    } else {
      // Wait for bookings to load from API
      const timer = setTimeout(findAndOpen, 500)
      return () => clearTimeout(timer)
    }
  }, [searchParams, bookings])

  async function handleStatusChange(id, status, reason = "") {
    // Optimistically update cache with new status
    const prevBookings = [...bookings];
    const updatedBookings = prevBookings.map((b) =>
      b.id === id || b.booking_id === id ? { ...b, status } : b,
    );
    setProcessingBooking({ id: String(id), status });
    writeCache(CACHE_KEYS.BOOKINGS, updatedBookings);

    try {
      let response;
      if (status === "rejected" && reason) {
        response = await api.updateBookingStatus(id, status, { remarks: reason });
      } else {
        response = await api.updateBookingStatus(id, status);
      }
      if (response?.data?.email_notification_sent === false) {
        toast.error(
          response.data.email_notification_message ||
            `Booking ${status} but its email notification could not be sent.`,
        );
      } else {
        toast.success(`Booking ${status === "approved" || status === "confirmed" ? "confirmed" : status === "rejected" ? "rejected" : "updated"} successfully`);
      }
      // Re-fetch cached data and invalidate health cache
      refetchBookings();
      invalidateCache(CACHE_KEYS.HEALTH);
      window.dispatchEvent(new Event("cacheInvalidated"));
      return true;
    } catch (err) {
      // Rollback cache
      writeCache(CACHE_KEYS.BOOKINGS, prevBookings);
      const errorData = err?.response?.data;
      const conflictDetails = [
        ...formatBookingConflictDetails(errorData?.conflicts),
        ...formatBookingConflictSuggestions(errorData?.suggestions),
      ];
      toast.error(
        errorData?.message || "Could not update the booking status.",
        conflictDetails.length > 0
          ? { details: conflictDetails, duration: 10000 }
          : {},
      );
      return false;
    } finally {
      setProcessingBooking(null);
    }
  }

  async function handleDeleteBooking(id) {
    try {
      await api.deleteBooking(id);
      toast.success("Booking removed successfully.");
      setSelectedBooking(null);
      invalidateCache(CACHE_KEYS.BOOKINGS);
      invalidateCache(CACHE_KEYS.HEALTH);
      window.dispatchEvent(new Event("cacheInvalidated"));
      return true;
    } catch (error) {
      toast.error(
        error?.response?.data?.message || "Could not remove the booking.",
      );
      return false;
    }
  }

  async function handleRequestBookingRemoval(id) {
    try {
      await api.requestBookingRemoval(id);
      toast.success("Removal request sent for review.");
      return true;
    } catch (error) {
      toast.error(
        error?.response?.data?.message || "Could not send the removal request.",
      );
      return false;
    }
  }

  // Real requests only: special events are never counted, listed or bulk-deleted
  const requests = bookings.filter((b) => !isSpecialEvent(b));
  const requestIds = new Set(
    requests.map((booking) => String(booking.id || booking.booking_id)),
  );
  const sharedRequests = calendarBookings.filter(
    (booking) =>
      booking.is_cross_barangay &&
      !isSpecialEvent(booking) &&
      !requestIds.has(String(booking.id || booking.booking_id)),
  );
  const visibleRequests = [...requests, ...sharedRequests];

  const workflowStats = getBookingWorkflowStats(visibleRequests);

  // Helper to normalize the rejection handler — accepts (id, status) or (id, status, reason)
  const safeReject = async (id, reason) => {
    return handleStatusChange(id, "rejected", reason);
  };

  // Apply tab + search + barangay filtering
  const filteredBookings = visibleRequests.filter((b) => {
    const rawStatus = (b.status || "").toLowerCase();
    const status = rawStatus === "approved" ? "confirmed" : rawStatus;
    if (activeTab === "all") {
      /* show all */
    } else if (activeTab === "pending") {
      if (!isDisplacedBooking(b)) return false;
    } else {
      const selectedStatus = activeTab === "approved" ? "confirmed" : activeTab;
      if (status !== selectedStatus) return false;
    }

    if (
      activeTab === "approved" &&
      approvedReferenceSearch.trim() &&
      !String(b.reference_id || "")
        .toLowerCase()
        .includes(approvedReferenceSearch.trim().toLowerCase())
    ) {
      return false;
    }

    const searchText = search.toLowerCase();
    if (searchText) {
      const resource = getBookingResourceNames(b).join(", ");
      const fullName =
        b.is_cross_barangay
          ? b.calendar_label || `${b.barangay || "Other barangay"} request`
          : b.full_name || b.requester || b.user_name || b.user?.full_name || "";
      const submittedBy = getSubmissionAccount(b);
      const purpose = b.is_cross_barangay
        ? ""
        : b.purpose || b.reason || b.description || "";
      const bookingId = b.id || b.booking_id || "";
      const combined =
        `${resource} ${fullName} ${submittedBy.name} ${submittedBy.email} ${b.barangay || ""} ${purpose} ${bookingId}`.toLowerCase();
      if (!combined.includes(searchText)) return false;
    }

    const barangayName =
      b.barangay ||
      b.user?.barangay ||
      b.user?.full_name ||
      b.user?.name ||
      b.name ||
      "";
    if (barangayFilter !== "all" && barangayName !== barangayFilter) {
      return false;
    }

    return true;
  });

  // Distinct barangay list for filter dropdown
  const barangayOptions = Array.from(
    new Set(
      visibleRequests.map(
        (b) =>
          b.barangay ||
          b.user?.barangay ||
          b.user?.full_name ||
          b.user?.name ||
          b.name ||
          "Poblacion",
      ),
    ),
  ).sort();

  const displayedBookings = activeTab === "approved"
    ? sortConfirmedBookingsUpcomingFirst(filteredBookings)
    : filteredBookings;

  return (
    <div className="pb-12 space-y-6">
      {shouldShowNeedsAttentionBanner(workflowStats.needsAttention) && (
        <div className="flex flex-col gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 sm:flex-row sm:items-center sm:justify-between">
          <div>
            <p className="text-sm font-semibold text-amber-900">
              {workflowStats.needsAttention}{" "}
              {workflowStats.needsAttention === 1
                ? "booking needs"
                : "bookings need"}{" "}
              attention
            </p>
            <p className="mt-1 text-xs text-amber-800">
              These bookings were displaced by a higher-priority booking.
            </p>
          </div>
          <button
            type="button"
            onClick={() => setActiveTab("pending")}
            className="inline-flex shrink-0 items-center justify-center rounded-lg border border-amber-300 bg-white px-3 py-2 text-xs font-semibold text-amber-900 transition hover:bg-amber-100"
          >
            View needs attention
          </button>
        </div>
      )}

      {/* Booking workflow summary */}
      <div className="grid grid-cols-2 gap-3 mb-4 lg:grid-cols-4">
          {[
            { label: "Today", value: workflowStats.today, Icon: Calendar, color: "text-blue-600" },
            { label: "Upcoming", value: workflowStats.upcoming, Icon: Clock, color: "text-green-600" },
            { label: "Needs attention", value: workflowStats.needsAttention, Icon: ClipboardList, color: "text-amber-600" },
            { label: "Displaced this month", value: workflowStats.displacedThisMonth, Icon: X, color: "text-rose-600" },
          ].map((stat) => (
            <div
              key={stat.label}
              className="relative rounded-xl border border-line bg-white p-3 shadow-xs"
            >
              <div className="flex items-center justify-between">
                <p className={`font-mono text-2xl font-bold ${stat.color || "text-ink"}`}>
                  {stat.value}
                </p>
                {stat.Icon && <stat.Icon size={18} className={stat.color ? `${stat.color} opacity-70` : "text-steel opacity-50"} />}
              </div>
              <p className={`mt-1 text-[10px] uppercase tracking-wider font-semibold ${stat.color || "text-steel"}`}>
                {stat.label}
              </p>
            </div>
          ))}
        </div>
        <p className="-mt-4 text-right text-xs text-slate-500">
          Total bookings: {statsLoading ? "Loading…" : bookingStats.total ?? 0}
        </p>
        {user?.role !== "admin" && (
          <p className="-mt-4 text-xs text-slate-500">
            Counts reflect bookings available to your account. Other barangays’ requests show limited details.
          </p>
        )}

        {/* Consolidated Toolbar — matches Overview.jsx layout */ }
        {activeTab === "approved" && (
          <div className="mb-3 max-w-sm">
            <label htmlFor="approved-reference-search" className="mb-1 block text-xs font-medium text-steel">
              Search confirmed booking by reference
            </label>
            <div className="relative">
              <Search
                size={14}
                className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-steel"
              />
              <input
                id="approved-reference-search"
                type="search"
                placeholder="Enter reference ID (e.g. JBG-2026-0001)"
                value={approvedReferenceSearch}
                onChange={(event) => setApprovedReferenceSearch(event.target.value)}
                className="w-full rounded-lg border border-line bg-white py-2 pl-10 pr-3 text-xs outline-none focus:border-brand"
              />
            </div>
          </div>
        )}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-4">
          {/* Left: Status Filter Pills */ }
          <div className="flex overflow-x-auto gap-2 pb-1 no-scrollbar whitespace-nowrap w-full sm:w-auto">
            <button
              onClick={() => setActiveTab("pending")}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                activeTab === "pending"
                                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}
            >
              Needs attention
              {workflowStats.needsAttention > 0 && (
                <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-bold text-amber-800">
                  {workflowStats.needsAttention}
                </span>
              )}
            </button>
            <button
              onClick={() => setActiveTab("approved")}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                activeTab === "approved"
                                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}
            >
              Confirmed
            </button>
            <button
              onClick={() => setActiveTab("rejected")}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                activeTab === "rejected"
                                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}
            >
              Cancelled
            </button>
            <button
              onClick={() => setActiveTab("all")}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                activeTab === "all"
                                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}
            >
              All
            </button>
          </div>

          {/* Right: Search & Dropdown & View Mode */ }
          <div className="flex items-center gap-2 w-full sm:w-auto">
            <div className="relative w-64">
              <Search
                size={14}
                className="absolute left-3 top-[52%] -translate-y-1/2 text-steel pointer-events-none w-4 h-4 flex items-center"
              />
              <input
                type="text"
                placeholder="Search resources, applicants..."
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="w-full text-xs py-2 pl-10 pr-3 rounded-lg border border-line bg-paper outline-none focus:border-brand"
              />
            </div>
            <select
              value={barangayFilter}
              onChange={(e) => setBarangayFilter(e.target.value)}
              className="text-xs py-1.5 px-2.5 rounded-lg border border-line bg-paper shrink-0 outline-none focus:border-brand"
            >
              <option value="all">Show: All Barangays</option>
              {barangayOptions.map((bg) => (
                <option key={bg} value={bg}>
                  {bg}
                </option>
              ))}
            </select>
            <div className="flex items-center gap-1 bg-gray-50/50 p-1 rounded-lg border border-line">
              <button
                onClick={() => setViewMode("card")}
                className={`p-1.5 rounded transition text-sm font-medium ${
                  viewMode === "card"
                    ? "bg-white shadow border border-line text-ink"
                    : "text-steel hover:text-ink"
                }`}
                title="Card View"
              >
                <LayoutGrid size={14} />
              </button>
              <button
                onClick={() => setViewMode("table")}
                className={`p-1.5 rounded transition text-sm font-medium ${
                  viewMode === "table"
                    ? "bg-white shadow border border-line text-ink"
                    : "text-steel hover:text-ink"
                }`}
                title="Table View"
              >
                <Table2 size={14} />
              </button>
            </div>
          </div>
        </div>

        {/* Content Section */}
        {loading ? (
          viewMode === "card" ? (
            <div className="grid grid-cols-2 gap-4 w-full max-w-full sm:grid-cols-2 lg:grid-cols-4">
              {Array.from({ length: 6 }).map((_, i) => (
                <SkeletonBookingCard key={`skeleton-card-${i}`} />
              ))}
            </div>
          ) : (
            <div className="w-full max-w-full overflow-x-auto rounded-xl border border-line bg-white">
              <table className="w-full min-w-[900px]">
                <thead className="border-b border-line bg-gray-50">
                  <tr>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Resource
                    </th>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Applicant
                    </th>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Barangay
                    </th>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Contact
                    </th>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Date & Time
                    </th>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Purpose
                    </th>
                    <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                      Status
                    </th>
                    <th className="px-4 py-3 text-right text-[12px] font-semibold text-steel">
                      Actions
                    </th>
                  </tr>
                </thead>
                <tbody>
                  {Array.from({ length: 5 }).map((_, i) => (
                    <SkeletonBookingTableRow key={`skeleton-row-${i}`} />
                  ))}
                </tbody>
              </table>
            </div>
          )
        ) : filteredBookings.length === 0 ? (
          <div className="text-center py-12 border border-dashed border-line rounded-xl bg-gray-50/50">
            <p className="text-[14px] text-steel">
              {getBookingEmptyMessage(activeTab)}
            </p>
          </div>
        ) : viewMode === "table" ? (
          <div className="w-full max-w-full overflow-x-auto rounded-xl border border-line bg-white">
            <table className="w-full min-w-[900px]">
              <thead className="border-b border-line bg-gray-50">
                <tr>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel min-w-[150px]">
                    Resource
                  </th>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                    Applicant
                  </th>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                    Barangay
                  </th>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                    Contact
                  </th>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                    Date & Time
                  </th>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                    Purpose
                  </th>
                  <th className="px-4 py-3 text-left text-[12px] font-semibold text-steel">
                    Status
                  </th>
                  <th className="px-4 py-3 text-right text-[12px] font-semibold text-steel">
                    Actions
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {displayedBookings.map((b) => {
                  const bookingId = b.id || b.booking_id;
                  const isCrossBarangay = b.is_cross_barangay === true;
                  const resourceName = getBookingResourceNames(b).join(", ");
                  const barangayName =
                    b.barangay ||
                    b.user?.barangay ||
                    b.user?.full_name ||
                    b.user?.name ||
                    b.name ||
                    "Poblacion";
                  const fullName = isCrossBarangay
                    ? `${barangayName} request`
                    : b.full_name ||
                      b.requester ||
                      b.user_name ||
                      b.user?.full_name ||
                      "Unknown Requestor";
                  const submittedBy = getSubmissionAccount(b);
                  const cellNumber =
                    isCrossBarangay
                      ? "—"
                      : b.cell_number || b.contact || b.phone || "N/A";
                  const purposeValue = isCrossBarangay
                    ? "—"
                    : b.purpose ||
                      b.reason ||
                      b.description ||
                      b.details ||
                      "No purpose provided";
                  const destination = isCrossBarangay
                    ? ""
                    : b.destination || b.travel_destination || "";
                  const attendees = b.attendees;
                  const hourlyEstimate =
                    !isCrossBarangay &&
                    String(b.resource_type || "").toLowerCase() === "vehicle"
                      ? calculateVehicleBookingEstimate(b)
                      : null;

                  const startDate = b.start_date || b.date;
                  const endDate = b.end_date || b.date;
                  const dateValue =
                    startDate && endDate && startDate !== endDate
                      ? `${startDate} to ${endDate}`
                      : startDate || "—";
                  const dailyEstimate = isCrossBarangay
                    ? null
                    : calculateFacilityBookingEstimate(b, resources);

                  let timeValue = "All Day";
                  if (b.start_time && b.end_time) {
                    timeValue = `${formatTimeTo12Hour(b.start_time)} - ${formatTimeTo12Hour(b.end_time)}`;
                  } else if (b.start_time) {
                    timeValue = formatTimeTo12Hour(b.start_time);
                  } else if (b.time) {
                    const parts = b.time.split("-");
                    if (parts.length === 2) {
                      timeValue = `${formatTimeTo12Hour(parts[0].trim())} - ${formatTimeTo12Hour(parts[1].trim())}`;
                    } else {
                      timeValue = formatTimeTo12Hour(b.time);
                    }
                  }

                  const isPendingItem =
                    (b.status || "").toLowerCase() === "pending";
                  const isDisplaced = isDisplacedBooking(b);
                  const isConfirmed =
                    ["confirmed", "approved"].includes(
                      (b.status || "").toLowerCase(),
                    );
                  const isProcessing =
                    processingBooking?.id === String(bookingId);
                  const statusText = b.status || "pending";
                  const statusColor =
                    statusText.toLowerCase() === "approved" ? "bg-status-approved" :
                    statusText.toLowerCase() === "rejected" ? "bg-status-rejected" :
                    "bg-status-pending";

                  return (
                    <tr key={bookingId} className="hover:bg-paper">
                      <td className="px-4 py-3 text-[13px] font-medium text-ink min-w-[150px] whitespace-normal">
                        {resourceName}
                      </td>
                      <td className="px-4 py-3 text-[13px]">
                        <div>{fullName}</div>
                        {!isCrossBarangay && (
                          <div className="mt-1 text-[11px] text-steel">
                            <span className="font-semibold">Submitted by:</span>{" "}
                            {submittedBy.name}
                            {submittedBy.email ? ` · ${submittedBy.email}` : ""}
                          </div>
                        )}
                      </td>
                      <td className="px-4 py-3 text-[13px] text-steel">
                        {barangayName}
                      </td>
                      <td className="px-4 py-3 text-[13px] text-steel">
                        {cellNumber}
                      </td>
                      <td className="px-4 py-3 text-[13px]">
                        <div className="flex items-center gap-1.5">
                          <Calendar size={13} className="text-steel" />
                          <span>{dateValue}</span>
                        </div>
                        <div className="flex items-center gap-1.5 text-steel mt-1 font-mono text-[12px]">
                          <Clock size={13} className="text-steel" />
                          <span>{timeValue}</span>
                        </div>
                      </td>
                      <td className="max-w-[280px] whitespace-normal px-4 py-3 text-[13px] text-steel">
                        <div>{purposeValue}</div>
                        {!isCrossBarangay && b.priority_category?.name && (
                          <div className="mt-1 text-xs text-slate-600">
                            {b.priority_category.name}
                            {canModerate && (
                              <span className="ml-1 rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700">
                                Tier {b.priority_tier ?? 4}
                              </span>
                            )}
                          </div>
                        )}
                        <div className="mt-1 flex flex-wrap gap-1">
                          {isConfirmed && !isCrossBarangay && (
                            <span className="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">
                              Auto-confirmed
                            </span>
                          )}
                          {canModerate && isDisplaced && (
                            <span className="rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800">
                              Displaced by higher priority
                              {b.displaced_at
                                ? ` · ${formatDisplacementDate(b.displaced_at)}`
                                : ""}
                            </span>
                          )}
                        </div>
                        {destination && (
                          <div className="mt-1 text-xs">Destination: {destination}</div>
                        )}
                        {hourlyEstimate && (
                          <div className="mt-2 space-y-0.5 border-t border-line pt-2 text-xs text-blue-800">
                            <p>
                              <strong>Duration:</strong>{" "}
                              {formatRentalDuration(hourlyEstimate.durationMinutes)}
                            </p>
                            <p>
                              <strong>Billable hours:</strong>{" "}
                              {hourlyEstimate.billableHours} (partial hours round up)
                            </p>
                            <p>
                              <strong>Estimated total:</strong>{" "}
                              {formatResourcePrice(hourlyEstimate.total)}
                            </p>
                          </div>
                        )}
                        {dailyEstimate && (
                          <div className="mt-2 space-y-0.5 border-t border-line pt-2 text-xs text-blue-800">
                            <p>
                              <strong>Daily rate:</strong>{" "}
                              {formatResourcePrice(dailyEstimate.dailyRate)}
                            </p>
                            <p>
                              <strong>Booked days:</strong>{" "}
                              {dailyEstimate.billableDays}
                            </p>
                            <p>
                              <strong>Estimated total:</strong>{" "}
                              {dailyEstimate.total === null
                                ? "Rate not configured"
                                : formatResourcePrice(dailyEstimate.total)}
                            </p>
                          </div>
                        )}
                      </td>
                      <td className="px-4 py-3">
                        <StatusBadge status={b.status} />
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex justify-end gap-1.5">
                          {canModerate && isDisplaced && (
                            <button
                              type="button"
                              disabled
                              title="Undo displacement is not available yet."
                              className="w-full cursor-not-allowed rounded-lg border border-slate-200 px-2 py-1.5 text-xs font-semibold text-slate-400"
                            >
                              Undo displacement
                            </button>
                          )}
                          {canModerate && isPendingItem && (
                            <>
                              <button
                                onClick={() =>
                                  handleStatusChange(bookingId, "approved")
                                }
                                disabled={isProcessing}
                                className="w-full py-1.5 text-xs font-semibold rounded-lg bg-brand text-white flex items-center justify-center gap-1 transition duration-150 hover:bg-brand-dark active:scale-95 disabled:cursor-wait disabled:opacity-70"
                                title="Approve"
                              >
                                {isProcessing &&
                                processingBooking.status === "approved" ? (
                                  <>
                                    <Loader2 size={12} className="animate-spin" /> Approving...
                                  </>
                                ) : (
                                  <>
                                    <Check size={12} /> Approve
                                  </>
                                )}
                              </button>
                              <button
                                onClick={() => {
                                  setRejectBooking(b);
                                  setRejectModalOpen(true);
                                }}
                                disabled={isProcessing}
                                className="w-full py-1.5 text-xs font-semibold rounded-lg border border-status-rejected bg-status-rejectedBg flex items-center justify-center gap-1 transition duration-150 hover:bg-rose-100 active:scale-95 disabled:cursor-wait disabled:opacity-70"
                                title="Reject"
                              >
                                <X size={12} /> Reject
                              </button>
                            </>
                          )}
                          {!canModerate && (
                            <button
                              onClick={() => {}}
                              className="w-full py-1.5 text-xs font-semibold rounded-lg border border-line text-steel hover:bg-paper flex items-center justify-center"
                              title="View"
                            >
                              <FileText size={12} /> View
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        ) : (
          // Card View
          <div className="grid grid-cols-1 gap-4 w-full max-w-full sm:grid-cols-2 lg:grid-cols-4">{displayedBookings.map((b) => {
              const bookingId = b.id || b.booking_id;
              const isCrossBarangay = b.is_cross_barangay === true;
              const resourceNames = getBookingResourceNames(b);
              const resourceName = resourceNames.join(", ");
              const barangayName =
                b.barangay ||
                b.user?.barangay ||
                b.user?.full_name ||
                b.user?.name ||
                b.name ||
                "Poblacion";
              const fullName = isCrossBarangay
                ? `${barangayName} request`
                : b.full_name ||
                  b.requester ||
                  b.user_name ||
                  b.user?.full_name ||
                  "Unknown Requestor";
              const submittedBy = getSubmissionAccount(b);
              const cellNumber =
                isCrossBarangay
                  ? "—"
                  : b.cell_number || b.contact || b.phone || "N/A";
              const purposeValue = isCrossBarangay
                ? "—"
                : b.purpose ||
                  b.reason ||
                  b.description ||
                  b.details ||
                  "No purpose provided";
              const purposeDisplay = ["n/a", "na", "none"].includes(
                String(purposeValue).trim().toLowerCase(),
              )
                ? "Not provided"
                : purposeValue;
              const destination = isCrossBarangay
                ? ""
                : b.destination || b.travel_destination || "";
              const attendees = isCrossBarangay ? null : b.attendees;
              const hourlyEstimate =
                !isCrossBarangay &&
                String(b.resource_type || "").toLowerCase() === "vehicle"
                  ? calculateVehicleBookingEstimate(b)
                  : null;

              const startDate = b.start_date || b.date;
              const endDate = b.end_date || b.date;
              let dateValue = "—";
              if (startDate && endDate && startDate !== endDate) {
                dateValue = `${startDate} to ${endDate}`;
              } else if (startDate) {
                dateValue = startDate;
              }
              const dailyEstimate = isCrossBarangay
                ? null
                : calculateFacilityBookingEstimate(b, resources);

              let timeValue = "All Day";
              if (b.start_time && b.end_time) {
                timeValue = `${formatTimeTo12Hour(b.start_time)} - ${formatTimeTo12Hour(b.end_time)}`;
              } else if (b.start_time) {
                timeValue = formatTimeTo12Hour(b.start_time);
              } else if (b.time) {
                const parts = b.time.split("-");
                if (parts.length === 2) {
                  timeValue = `${formatTimeTo12Hour(parts[0].trim())} - ${formatTimeTo12Hour(parts[1].trim())}`;
                } else {
                  timeValue = formatTimeTo12Hour(b.time);
                }
              }

              const isPendingItem =
                (b.status || "").toLowerCase() === "pending";
              const isDisplaced = isDisplacedBooking(b);
              const isConfirmed =
                ["confirmed", "approved"].includes(
                  (b.status || "").toLowerCase(),
                );
              const isProcessing =
                processingBooking?.id === String(bookingId);
              const isApproving =
                isProcessing && processingBooking.status === "approved";
              const statusText = b.status || "pending";
              const normalizedStatus = statusText.toLowerCase();
              const statusBadgeClasses =
                normalizedStatus === "pending"
                  ? "border-amber-200 bg-amber-50/80 text-amber-700"
                  : normalizedStatus === "rejected"
                    ? "border-rose-200 bg-rose-50/90 text-rose-700"
                    : normalizedStatus === "approved" || normalizedStatus === "confirmed"
                      ? "border-blue-200 bg-blue-50/90 text-blue-700"
                      : "border-slate-200 bg-white/90 text-slate-600";
              const resourceImages = getBookingResourceImages(b, resources);
              const visibleResourceImages =
                resourceImages.length > 4
                  ? resourceImages.slice(0, 4)
                  : resourceImages;

              return (
                <div
                  key={bookingId}
                  onClick={() => setSelectedBooking(b)}
                  className="group flex h-full cursor-pointer flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm transition duration-200 hover:-translate-y-0.5 hover:border-slate-300 hover:shadow-lg"
                >
                  <div className="relative h-32 w-full shrink-0 overflow-hidden bg-slate-100">
                    <div
                      className={`grid h-full w-full ${
                        resourceImages.length === 1
                          ? "grid-cols-1"
                          : "grid-cols-2"
                      } ${resourceImages.length > 2 ? "grid-rows-2" : ""} gap-0.5`}
                    >
                      {visibleResourceImages.map((resource, index) => {
                        const showOverflow =
                          resourceImages.length > 4 && index === 3;
                        const spanFinalTile =
                          resourceImages.length === 3 && index === 2;

                        return (
                          <div
                            key={`${resource.id}-${index}`}
                            className={`relative min-h-0 overflow-hidden bg-slate-200 ${
                              spanFinalTile ? "col-span-2" : ""
                            }`}
                          >
                            {resource.image ? (
                              <img
                                src={resource.image}
                                alt={resource.name}
                                className="h-full w-full object-cover transition duration-300 group-hover:scale-[1.02]"
                              />
                            ) : (
                              <div className="flex h-full w-full flex-col items-center justify-center gap-1 px-2 text-center text-slate-500">
                                <ImageIcon
                                  size={20}
                                  strokeWidth={1.5}
                                  className="shrink-0 opacity-60"
                                />
                                <span className="line-clamp-2 text-[10px] font-medium">
                                  {resource.name}
                                </span>
                              </div>
                            )}
                            {resource.image &&
                              resourceImages.length > 1 &&
                              !showOverflow && (
                              <span className="absolute inset-x-0 bottom-0 truncate bg-gradient-to-t from-slate-950/75 to-transparent px-2 pb-1 pt-4 text-[9px] font-semibold text-white">
                                {resource.name}
                              </span>
                            )}
                            {showOverflow && (
                              <div className="absolute inset-0 flex items-center justify-center bg-slate-950/65 text-lg font-bold text-white">
                                +{resourceImages.length - 3}
                              </div>
                            )}
                          </div>
                        );
                      })}
                    </div>
                    <span className={`absolute right-3 top-3 z-10 rounded-full border px-2.5 py-1 text-[11px] font-semibold capitalize shadow-sm backdrop-blur-sm ${statusBadgeClasses}`}>
                      {b.status || "PENDING"}
                    </span>
                    {resourceNames.length > 1 && (
                      <span className="absolute left-3 top-3 rounded-full border border-white/70 bg-white/90 px-2.5 py-1 text-[10px] font-semibold text-slate-700 shadow-sm backdrop-blur-sm">
                        {resourceNames.length} resources
                      </span>
                    )}
                    <div className="absolute bottom-2 left-2 z-10 flex flex-wrap gap-1">
                      {isConfirmed && !isCrossBarangay && (
                        <span className="rounded-full border border-emerald-100 bg-white/95 px-2 py-1 text-[9px] font-semibold text-emerald-700 shadow-sm">
                          Auto-confirmed
                        </span>
                      )}
                      {canModerate && isDisplaced && (
                        <span className="rounded-full border border-amber-200 bg-white/95 px-2 py-1 text-[9px] font-semibold text-amber-800 shadow-sm">
                          Displaced by higher priority
                          {b.displaced_at
                            ? ` · ${formatDisplacementDate(b.displaced_at)}`
                            : ""}
                        </span>
                      )}
                    </div>
                  </div>

                  <div className="flex flex-1 flex-col p-3">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <h3
                          className="line-clamp-2 text-sm font-bold leading-snug text-slate-900"
                          title={resourceName}
                        >
                          {resourceName}
                        </h3>
                      </div>
                    </div>
                    {!isCrossBarangay && b.priority_category?.name && (
                      <div className="mt-1 flex flex-wrap items-center gap-1.5">
                        <span className="rounded-full bg-slate-100 px-2 py-1 text-[10px] font-medium text-slate-700">
                          {b.priority_category.name}
                        </span>
                        {canModerate && (
                          <span className="rounded-full bg-violet-50 px-2 py-1 text-[9px] font-semibold text-violet-700">
                            Tier {b.priority_tier ?? 4}
                          </span>
                        )}
                      </div>
                    )}

                    <div className="mt-2.5 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-[10px] font-medium text-slate-600">
                      <span className="inline-flex items-center gap-1.5">
                        <Calendar size={13} className="shrink-0 text-slate-400" />
                        {dateValue}
                      </span>
                      <span className="inline-flex items-center gap-1.5">
                        <Clock size={13} className="shrink-0 text-slate-400" />
                        {timeValue}
                      </span>
                    </div>

                    {hourlyEstimate && (
                      <div className="mt-2.5 rounded-xl border border-blue-100 bg-blue-50/70 p-2.5">
                        <div className="flex items-start justify-between gap-2">
                          <div>
                            <p className="text-[9px] font-semibold uppercase tracking-wide text-blue-700">
                              Estimated total
                            </p>
                            <p className="mt-0.5 text-base font-bold leading-tight text-blue-950">
                              {formatResourcePrice(hourlyEstimate.total)}
                            </p>
                          </div>
                          <span className="rounded-full border border-blue-100 bg-white px-2 py-1 text-[9px] font-semibold text-blue-800">
                            {hourlyEstimate.billableHours}{" "}
                            {hourlyEstimate.billableHours === 1 ? "billable hr" : "billable hrs"}
                          </span>
                        </div>
                        <p className="mt-1.5 text-[10px] text-blue-800">
                          <strong>Duration:</strong>{" "}
                          {formatRentalDuration(hourlyEstimate.durationMinutes)}
                          <span className="mx-1.5 text-blue-300">·</span>
                          Partial hours round up
                        </p>
                        {hourlyEstimate.resourceEstimates.length > 1 && (
                          <div className="mt-2 border-t border-blue-100 pt-1.5">
                            <div className="grid grid-cols-1 gap-x-3 gap-y-1 sm:grid-cols-2">
                              {hourlyEstimate.resourceEstimates.map(
                                (resource, index) => (
                                  <div
                                    key={`${resource.name}-${index}`}
                                    className="flex min-w-0 items-center justify-between gap-2 text-[9px] text-blue-900"
                                  >
                                    <span className="min-w-0 truncate">
                                      {resource.name}
                                    </span>
                                    <strong className="shrink-0 text-right">
                                      {formatResourcePrice(resource.total)}
                                    </strong>
                                  </div>
                                ),
                              )}
                            </div>
                          </div>
                        )}
                      </div>
                    )}

                    {dailyEstimate && (
                      <div className="mt-2.5 rounded-xl border border-blue-100 bg-blue-50/70 p-2.5">
                        <div className="flex items-start justify-between gap-2">
                          <div>
                            <p className="text-[9px] font-semibold uppercase tracking-wide text-blue-700">
                              Estimated total
                            </p>
                            <p className="mt-0.5 text-base font-bold leading-tight text-blue-950">
                              {dailyEstimate.total === null
                                ? "Rate not configured"
                                : formatResourcePrice(dailyEstimate.total)}
                            </p>
                          </div>
                          <span className="rounded-full border border-blue-100 bg-white px-2 py-1 text-[9px] font-semibold text-blue-800">
                            {dailyEstimate.billableDays}{" "}
                            {dailyEstimate.billableDays === 1
                              ? "booked day"
                              : "booked days"}
                          </span>
                        </div>
                        <p className="mt-1.5 text-[10px] text-blue-800">
                          <strong>Daily rate:</strong>{" "}
                          {formatResourcePrice(dailyEstimate.dailyRate)}
                          <span className="mx-1.5 text-blue-300">·</span>
                          Inclusive calendar days
                        </p>
                      </div>
                    )}

                    {isCrossBarangay ? (
                      <div className="mt-2.5 rounded-xl border border-slate-200 bg-white p-2.5">
                        <div className="flex items-center gap-2 text-[10px] text-slate-600">
                          <Building2 size={13} className="shrink-0 text-slate-400" />
                          <p>
                            <strong className="text-slate-700">Barangay:</strong>{" "}
                            {barangayName}
                          </p>
                        </div>
                      </div>
                    ) : (
                    <div className="mt-2.5 rounded-xl border border-slate-200 bg-white p-2.5">
                      <div className="flex min-w-0 items-center gap-2 text-[10px]">
                        <User size={13} className="shrink-0 text-slate-400" />
                        <p className="min-w-0 truncate text-slate-700">
                          <strong className="text-slate-800">{fullName}</strong>
                          <span className="mx-1 text-slate-300">·</span>
                          {barangayName}
                        </p>
                      </div>
                      <div className="mt-1 flex min-w-0 items-start gap-2 text-[10px] text-slate-600">
                        <User size={12} className="shrink-0 text-slate-400" />
                        <p
                          className="min-w-0 break-all"
                          title={`${submittedBy.name}${submittedBy.email ? ` · ${submittedBy.email}` : ""}`}
                        >
                          <strong className="text-slate-700">Submitted by:</strong>{" "}
                          {submittedBy.name}
                          {submittedBy.email && (
                            <span className="block text-[9px] text-slate-500">
                              {submittedBy.email}
                            </span>
                          )}
                        </p>
                      </div>
                      <div className="mt-2 grid grid-cols-1 gap-x-3 gap-y-1.5 text-[10px] text-slate-600 sm:grid-cols-2">
                        <div className="flex min-w-0 items-center gap-1.5">
                          <Phone size={12} className="shrink-0 text-slate-400" />
                          <span className="truncate font-mono">{cellNumber}</span>
                        </div>
                        {destination && (
                          <div className="flex min-w-0 items-center gap-1.5">
                            <MapPin size={12} className="shrink-0 text-slate-400" />
                            <span className="truncate">{destination}</span>
                          </div>
                        )}
                        <div className="flex min-w-0 items-center gap-1.5 sm:col-span-2">
                          <FileText size={12} className="shrink-0 text-slate-400" />
                          <span className="min-w-0 truncate">
                            <strong className="text-slate-700">Purpose:</strong>{" "}
                            {purposeDisplay}
                          </span>
                        </div>
                        {attendees !== null && attendees !== undefined && attendees !== "" && (
                          <div className="flex items-center gap-1.5 sm:col-span-2">
                            <User size={12} className="shrink-0 text-slate-400" />
                            <span>
                              <strong className="text-slate-700">Attendees:</strong>{" "}
                              {attendees}
                            </span>
                          </div>
                        )}
                      </div>
                    </div>
                    )}

                  {canModerate && isPendingItem && (
                    <div className="mt-auto grid grid-cols-2 gap-2 pt-3">
                      <button
                        onClick={(event) => {
                          event.stopPropagation();
                          handleStatusChange(bookingId, "approved");
                        }}
                        disabled={isProcessing}
                        className="flex min-h-9 items-center justify-center gap-1.5 rounded-lg bg-blue-600 py-2 text-xs font-semibold text-white transition duration-150 hover:bg-blue-700 active:scale-95 disabled:cursor-wait disabled:opacity-70"
                      >
                        {isApproving ? (
                          <>
                            <Loader2 size={14} className="animate-spin" /> Approving...
                          </>
                        ) : (
                          <>
                            <Check size={14} /> Approve
                          </>
                        )}
                      </button>
                      <button
                        onClick={(event) => {
                          event.stopPropagation();
                          setRejectBooking(b);
                          setRejectModalOpen(true);
                        }}
                        disabled={isProcessing}
                        className="flex min-h-9 items-center justify-center gap-1.5 rounded-lg border border-rose-200 bg-rose-50 py-2 text-xs font-semibold text-rose-700 transition duration-150 hover:bg-rose-100 active:scale-95 disabled:cursor-wait disabled:opacity-70"
                      >
                        <X size={14} /> Reject
                      </button>
                    </div>
                  )}
                  {canModerate && isDisplaced && (
                    <button
                      type="button"
                      disabled
                      title="Undo displacement is not available yet."
                      onClick={(event) => event.stopPropagation()}
                      className="mt-2 min-h-9 w-full cursor-not-allowed rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-400"
                    >
                      Undo displacement
                    </button>
                  )}
                  </div>
                </div>
              );
            })}
          </div>
        )}

      {/* Reject Modal */}
      {rejectModalOpen && rejectBooking && (
        <RejectModal
          booking={rejectBooking}
          isSubmitting={
            processingBooking?.id ===
            String(rejectBooking.id || rejectBooking.booking_id)
          }
          onClose={() => {
            setRejectModalOpen(false);
            setRejectBooking(null);
          }}
          onConfirm={async (reason) => {
            const rejected = await safeReject(
              rejectBooking.id || rejectBooking.booking_id,
              reason,
            );
            if (rejected) {
              setRejectModalOpen(false);
              setRejectBooking(null);
            }
          }}
        />
      )}

      {/* Booking Detail Modal */}
      {selectedBooking && (
        <BookingDetailModal
          booking={selectedBooking}
          canModerate={canModerate}
          canRemoveApproved={canRemoveApproved}
          canRemovePending={canRemovePending}
          canRemoveRejected={user?.role === "admin"}
          canRequestRemoval={
            !["admin", "barangay_admin"].includes(user?.role) &&
            String(selectedBooking.owner_user_id) === String(user?.user_id)
          }
          onClose={() => {
            setSelectedBooking(null);
            navigate("/bookings", { replace: true });
          }}
          onApprove={(id) => {
            handleStatusChange(id, "approved");
            setSelectedBooking(null);
            navigate("/bookings", { replace: true });
          }}
          onReject={(id, reason) => {
            handleStatusChange(id, "rejected", reason);
            setSelectedBooking(null);
            navigate("/bookings", { replace: true });
          }}
          onDelete={handleDeleteBooking}
          onRequestRemoval={handleRequestBookingRemoval}
        />
      )}
    </div>
  );
}
