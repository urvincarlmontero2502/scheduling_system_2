import { useEffect, useState } from "react";
import * as api from "../api/endpoints";
import { useAuth } from "../context/AuthContext";
import { getTodayDateInManila } from "../utils/bookingDates";
import {
  calculateDailyBookingEstimate,
  formatResourcePrice,
  parseResourceInclusions,
} from "../utils/resourcePricing";
import { isSpecialEvent } from "../utils/specialEvents";
import {
  X,
  Calendar as CalendarIcon,
  MapPin,
  User,
  Phone,
  Mail,
  Home,
  ChevronLeft,
  ChevronRight,
  Building2,
  Loader2,
  Clock,
  Sparkles,
  CheckCircle2,
  Plus,
  Trash2,
} from "lucide-react";
import { findAvailableAlternativeResources } from "../utils/bookingAlternatives";
import PriorityCategoryPicker from "./PriorityCategoryPicker";
import SpecialEventReallocationPicker from "./SpecialEventReallocationPicker";
import {
  appendSpecialEventRelocations,
  createBookingFormData,
  createSpecialEventReallocationState,
  shouldShowBookingConflict,
} from "../utils/specialEventReallocationUi.js";

// Helper: robustly extract date parts from various formats
const parseDate = (dateStr) => {
  if (!dateStr) return null;
  const datePart = String(dateStr).split("T")[0];
  const parts = datePart.split("-").map(Number);
  if (parts.length !== 3) return null;
  const [y, m, d] = parts;
  if (!y || !m || !d) return null;
  return { y, m, d };
};

// Helper: match booking to resource ID
const isMatch = (booking, resourceId) => {
  const bookingResourceIds = Array.isArray(booking.resource_ids)
    ? booking.resource_ids
    : [];
  if (bookingResourceIds.some((id) => String(id) === String(resourceId))) {
    return true;
  }
  const bookingResourceId =
    booking.resource_id ??
    booking.item_id ??
    booking.resourceId ??
    booking.resource ??
    null;
  if (bookingResourceId != null) {
    return String(bookingResourceId) === String(resourceId);
  }
  return false;
};

// Helper: determine if status is approved
const isApprovedStatus = (status) => {
  const s = (status || "").toLowerCase();
  return s.includes("approv") || s.includes("accept") || s.includes("confirm") || s === "yes";
};

// Helper: determine if status is pending
const isPendingStatus = (status) => {
  const s = (status || "").toLowerCase();
  return (
    s.includes("pend") ||
    s.includes("request") ||
    s.includes("tentative") ||
    s.includes("submit") ||
    s.includes("waiting") ||
    s === "new"
  );
};

export default function FacilityBookingModal({
  isOpen,
  onClose,
  onSubmit,
  onOverrideApplied,
  selectedFacility,
  availableFacilities = [],
  availableVehicles = [],
}) {
  const { user } = useAuth();
  const isSuperAdmin = user?.role === "admin";
  const [formData, setFormData] = useState({
    start_date: "",
    end_date: "",
    start_time: "08:00",
    end_time: "17:00",
    priority_category_id: "",
    activity_title: "",
    first_name: "",
    middle_name: "",
    last_name: "",
    cell_number: "",
    email: "",
    address: "",
    attendees: "",
    destination: "",
    start_time_changed: false,
  });
  const [priorityCategories, setPriorityCategories] = useState([]);
  const [priorityCategoriesError, setPriorityCategoriesError] = useState("");
  const [priorityCategoriesLoading, setPriorityCategoriesLoading] = useState(false);
  const [priorityCategoriesRetryKey, setPriorityCategoriesRetryKey] = useState(0);
  const [currentMonthDate, setCurrentMonthDate] = useState(new Date());
  const [submitting, setSubmitting] = useState(false);
  const [pendingBookingId, setPendingBookingId] = useState(null);
  const [decisionStatus, setDecisionStatus] = useState("");
  const [decisionMessage, setDecisionMessage] = useState("");
  const [bookings, setBookings] = useState([]);
  const [suggestedSlots, setSuggestedSlots] = useState([]);
  const [submitAlternatives, setSubmitAlternatives] = useState([]);
  const [submitRecommendations, setSubmitRecommendations] = useState([]);
  const [loadingSlots, setLoadingSlots] = useState(false);
  const [submitError, setSubmitError] = useState(null);
  const [currentImageIndex, setCurrentImageIndex] = useState(0);
  const [selectedFacilities, setSelectedFacilities] = useState([]);
  const [selectedVehicles, setSelectedVehicles] = useState([]);
  const [showFacilityPicker, setShowFacilityPicker] = useState(false);
  const [facilityToAdd, setFacilityToAdd] = useState("");
  const [showVehiclePicker, setShowVehiclePicker] = useState(false);
  const [vehicleToAdd, setVehicleToAdd] = useState("");
  const [specialEventOverrideReason, setSpecialEventOverrideReason] = useState("");
  const [reallocationPlan, setReallocationPlan] = useState(null);
  const [reallocationChoices, setReallocationChoices] = useState({});
  const [reallocationSubmission, setReallocationSubmission] = useState(null);
  const [reallocationDialogOpen, setReallocationDialogOpen] = useState(false);
  const [relocationMonth, setRelocationMonth] = useState("");
  const [reallocationNotice, setReallocationNotice] = useState("");
  const [refreshingReallocation, setRefreshingReallocation] = useState(false);
  const [conflictDetailsHidden, setConflictDetailsHidden] = useState(false);
  const minimumBookingDate = getTodayDateInManila();
  const selectedPriorityCategory = priorityCategories.find(
    (category) =>
      String(category.id) === String(formData.priority_category_id),
  );

  const handleModalClose = () => {
    setPendingBookingId(null);
    setDecisionStatus("");
    setDecisionMessage("");
    setSubmitError(null);
    setSuggestedSlots([]);
    setSubmitAlternatives([]);
    setSubmitRecommendations([]);
    setShowVehiclePicker(false);
    setVehicleToAdd("");
    setSpecialEventOverrideReason("");
    setReallocationPlan(null);
    setReallocationChoices({});
    setReallocationSubmission(null);
    setReallocationDialogOpen(false);
    setRelocationMonth("");
    setReallocationNotice("");
    setConflictDetailsHidden(false);
    onClose();
  };

  const handleBookingAccepted = (response) => {
    const booking = response?.data?.booking || response?.data || {};
    if (booking.status === "processing" && booking.booking_id) {
      setPendingBookingId(booking.booking_id);
      setDecisionStatus("processing");
      setDecisionMessage("Checking availability...");
      return;
    }

    const relocatedEvents = (reallocationPlan?.affected_special_events || [])
      .map((event) => ({
        ...event,
        selectedCandidate: reallocationChoices[String(event.booking_id)],
      }))
      .filter((event) => event.selectedCandidate);
    if (isSuperAdmin && booking.priority_event_batch_id && relocatedEvents.length) {
      onOverrideApplied({
        batchId: booking.priority_event_batch_id,
        bookingId: booking.booking_id,
        events: relocatedEvents,
      });
      handleModalClose();
      return;
    } else {
      setDecisionMessage(
        booking.status === "cancelled"
          ? booking.cancellation_reason || "The booking could not be confirmed."
          : "Booking confirmed.",
      );
    }
    setPendingBookingId(null);
    setDecisionStatus(booking.status || "confirmed");
  };

  useEffect(() => {
    if (!isOpen || !pendingBookingId) return undefined;
    let active = true;
    let polling = false;
    const pollStatus = async () => {
      if (polling) return;
      polling = true;
      try {
        const { data } = await api.fetchBookingStatus(pendingBookingId);
        if (!active) return;
        if (data.status === "processing") {
          setDecisionMessage("Checking availability...");
          return;
        }
        setPendingBookingId(null);
        setDecisionStatus(data.status);
        setDecisionMessage(
          data.reason || (data.status === "confirmed" ? "Booking confirmed." : "Booking cancelled."),
        );
        if (data.status === "cancelled") {
          setSubmitError(data.reason || "The requested time slot was assigned to another booking.");
          setSuggestedSlots(data.suggestions || []);
          setSubmitAlternatives(data.alternatives || []);
          setSubmitRecommendations(data.recommendations || []);
        }
      } catch {
        if (active) setDecisionMessage("Still checking availability...");
      } finally {
        polling = false;
      }
    };

    pollStatus();
    const intervalId = window.setInterval(pollStatus, 3000);
    return () => {
      active = false;
      window.clearInterval(intervalId);
    };
  }, [isOpen, pendingBookingId]);

  useEffect(() => {
    if (isOpen) return;
    setPendingBookingId(null);
    setDecisionStatus("");
    setDecisionMessage("");
    setSubmitError(null);
  }, [isOpen]);

  useEffect(() => {
    if (!isOpen) return undefined;
    let active = true;
    setPriorityCategoriesLoading(true);
    setPriorityCategoriesError("");
    api
      .fetchPriorityCategories("facility")
      .then((response) => {
        if (active) {
          if (!Array.isArray(response.data)) {
            setPriorityCategories([]);
            setPriorityCategoriesError(
              "The server returned an invalid purpose category list.",
            );
            return;
          }
          setPriorityCategories(response.data);
        }
      })
      .catch(() => {
        if (active) {
          setPriorityCategories([]);
          setPriorityCategoriesError(
            "Could not load purpose categories.",
          );
        }
      })
      .finally(() => {
        if (active) setPriorityCategoriesLoading(false);
      });
    return () => {
      active = false;
    };
  }, [isOpen, priorityCategoriesRetryKey]);

  const resourceImages = selectedFacility?.images?.length
    ? selectedFacility.images
    : selectedFacility?.image
      ? [selectedFacility.image]
      : [];
  const facilityInclusions = parseResourceInclusions(
    selectedFacility?.inclusions,
  );
  const facilityEstimates = (
    selectedFacilities.length
      ? selectedFacilities
      : selectedFacility
        ? [selectedFacility]
        : []
  ).map((facility) => ({
    facility,
    estimate: calculateDailyBookingEstimate(
      formData.start_date,
      formData.end_date,
      facility.price_per_day,
    ),
  }));
  const dailyEstimate = facilityEstimates[0]?.estimate || null;
  const totalDailyEstimate = facilityEstimates.some(
    ({ estimate }) => !estimate || estimate.total === null,
  )
    ? null
    : facilityEstimates.reduce((total, { estimate }) => total + estimate.total, 0);
  const visibleImageIndex = Math.min(
    currentImageIndex,
    Math.max(resourceImages.length - 1, 0),
  );

  useEffect(() => {
    setCurrentImageIndex(0);
  }, [isOpen, selectedFacility?.resource_id, selectedFacility?.id]);

  useEffect(() => {
    if (!isOpen || !selectedFacility) {
      if (!isOpen) {
        setSelectedFacilities([]);
        setSelectedVehicles([]);
        setFormData((current) => ({ ...current, destination: "" }));
      }
      return;
    }

    setSelectedFacilities((current) =>
      current.some(
        (facility) =>
          String(facility.resource_id || facility.id) ===
          String(selectedFacility.resource_id || selectedFacility.id),
      )
        ? current
        : [selectedFacility],
    );
    setShowFacilityPicker(false);
    setFacilityToAdd("");
  }, [isOpen, selectedFacility?.resource_id, selectedFacility?.id]);

  // Load bookings so the calendar can show pending / approved days
  useEffect(() => {
    if (!isOpen) return;
    setCurrentMonthDate(new Date());
    const load = () =>
      api
        .fetchCalendarBookings?.()
        .then((res) => {
          const fetchedBookings = Array.isArray(res?.data) ? res.data : Array.isArray(res) ? res : [];
          setBookings(fetchedBookings);
        })
        .catch(() => {
          setBookings([]);
        });
    load();
    window.addEventListener("bookingUpdated", load);
    window.addEventListener("bookingChanged", load);
    return () => {
      window.removeEventListener("bookingUpdated", load);
      window.removeEventListener("bookingChanged", load);
    };
  }, [isOpen]);

  // Fetch available time slots when dates are selected
  const fetchSuggestedSlots = (date, resourceId) => {
    if (!date || !resourceId) {
      setSuggestedSlots([]);
      return;
    }
    setLoadingSlots(true);
    api
      .checkAvailability({
        resource_id: resourceId,
        date: date,
        start_time: formData.start_time,
        end_time: formData.end_time,
      })
      .then((res) => {
        const slots = res?.data?.available_slots || res?.available_slots || [];
        setSuggestedSlots(slots);
      })
      .catch(() => {
        setSuggestedSlots([]);
      })
      .finally(() => {
        setLoadingSlots(false);
      });
  };

  // Auto-fetch suggestions when a single date is selected
  useEffect(() => {
    if (!isOpen || !selectedFacility) return;
    if (formData.start_date && !formData.end_date && !formData.start_time_changed) {
      const resourceId = selectedFacility?.resource_id || selectedFacility?.id;
      fetchSuggestedSlots(formData.start_date, resourceId);
    }
  }, [formData.start_date, formData.end_date, isOpen, selectedFacility, formData.start_time_changed]);

  // Reset the flag when start_date changes (new date selection)
  useEffect(() => {
    if (!isOpen || !selectedFacility) return;
    if (formData.start_date) {
      setFormData((prev) => ({ ...prev, start_time_changed: false }));
    }
  }, [formData.start_date, isOpen, selectedFacility]);

  // EARLY RETURN — before hooks is OK because this is after ALL hooks
  if (!isOpen || !selectedFacility) return null;

  // Days of this resource that have approved / pending bookings
  const dayStatus = {};
  const facilitiesInRequest = selectedFacilities.length
    ? selectedFacilities
    : [selectedFacility];
  const selectedFacilityIds = facilitiesInRequest.map(
    (facility) => facility.resource_id || facility.id,
  );
  const selectedVehicleIds = selectedVehicles.map(
    (vehicle) => vehicle.resource_id || vehicle.id,
  );
  const selectedResourceIds = [...selectedFacilityIds, ...selectedVehicleIds];

  bookings.forEach((b) => {
    const isApproved = isApprovedStatus(b.status);
    const isPending = isPendingStatus(b.status);
    const isSpecial = isSpecialEvent(b);
    if (!isApproved && !isPending) return;

    const sameResource = selectedFacilityIds.some((id) => isMatch(b, id));
    if (!sameResource) return;

    const startParts = parseDate(b.start_date);
    const endParts = parseDate(b.end_date || b.start_date);
    if (!startParts || !endParts) return;

    const sy = startParts.y, sm = startParts.m, sd = startParts.d;
    const ey = endParts.y, em = endParts.m, ed = endParts.d;
    if (!sy || !ey) return;
    const cur = new Date(sy, sm - 1, sd);
    const last = new Date(ey, em - 1, ed);
    for (let i = 0; cur <= last && i < 366; i++) {
      const key = `${cur.getFullYear()}-${String(cur.getMonth() + 1).padStart(2, "0")}-${String(cur.getDate()).padStart(2, "0")}`;
      dayStatus[key] = dayStatus[key] || {};
      if (isSpecial) dayStatus[key].specialEvent = true;
      if (isApproved && !isSpecial) dayStatus[key].approved = true;
      if (isPending) dayStatus[key].pending = true;
      cur.setDate(cur.getDate() + 1);
    }
  });

  // Confirmed bookings are blocked by each facility's turnaround buffer.
  const toMins = (t) => {
    const m = String(t || "").match(/(\d{1,2}):(\d{2})\s*(AM|PM)?/i);
    if (!m) return null;
    let h = Number(m[1]);
    const ap = (m[3] || "").toUpperCase();
    if (ap === "PM" && h < 12) h += 12;
    if (ap === "AM" && h === 12) h = 0;
    return h * 60 + Number(m[2]);
  };
  const toDateTimeMins = (date, time, isEnd = false) => {
    const datePart = String(date || "").split("T")[0];
    const dayStart = Date.parse(`${datePart}T00:00:00Z`);
    if (!Number.isFinite(dayStart)) return null;
    return (
      dayStart / 60000 +
      (toMins(time) ?? (isEnd ? 24 * 60 : 0))
    );
  };
  const requestedStart = toDateTimeMins(
    formData.start_date,
    formData.start_time,
  );
  const requestedEnd = toDateTimeMins(
    formData.end_date,
    formData.end_time,
    true,
  );
  const bookingDurationMinutes =
    Number.isFinite(requestedStart) &&
    Number.isFinite(requestedEnd) &&
    requestedEnd > requestedStart
      ? Math.ceil(requestedEnd - requestedStart)
      : null;
  const findResourceConflict = (resource) => {
    if (!formData.start_date || !formData.end_date) return null;
    const resourceId = resource.resource_id || resource.id;
    const bufferMinutes = Math.max(0, Number(resource.buffer_minutes ?? 30));
    return bookings.find((booking) => {
      if (!isApprovedStatus(booking.status) || !isMatch(booking, resourceId)) {
        return false;
      }
      const bookingStart = toDateTimeMins(booking.start_date, booking.start_time);
      const bookingEnd = toDateTimeMins(
        booking.end_date || booking.start_date,
        booking.end_time,
        true,
      );
      if (
        [requestedStart, requestedEnd, bookingStart, bookingEnd].some(
          (value) => value === null,
        )
      ) {
        return true;
      }
      return (
        Math.max(requestedStart, bookingStart - bufferMinutes) <
        Math.min(requestedEnd, bookingEnd + bufferMinutes)
      );
    });
  };
  const conflictFacility = facilitiesInRequest.find(findResourceConflict);
  const conflict = conflictFacility
    ? findResourceConflict(conflictFacility)
    : null;
  const conflictVehicle = selectedVehicles.find(findResourceConflict);
  const BUFFER_MINUTES = Math.max(
    0,
    Number(conflictFacility?.buffer_minutes ?? selectedFacility.buffer_minutes ?? 30),
  );
  const hasAttendeeCapacityConflict = (facility) =>
    Boolean(
      formData.attendees &&
        facility.capacity &&
        Number(formData.attendees) > Number.parseInt(facility.capacity, 10),
    );
  const capacityConflictFacility = facilitiesInRequest.find(
    hasAttendeeCapacityConflict,
  );
  const availableFacilitiesForSelection = availableFacilities.filter((facility) => {
    const facilityId = facility.resource_id || facility.id;
    return (
      facilityId != null &&
      facility.type?.toLowerCase() === "facility" &&
      String(facility.status || "").toLowerCase() !== "maintenance" &&
      !selectedFacilityIds.some((id) => String(id) === String(facilityId)) &&
      !findResourceConflict(facility) &&
      !hasAttendeeCapacityConflict(facility)
    );
  });
  const vehiclesForAddition = availableVehicles
    .filter(
      (vehicle) =>
        (vehicle.resource_id || vehicle.id) != null &&
        vehicle.type?.toLowerCase() === "vehicle" &&
        String(vehicle.status || "").toLowerCase() !== "maintenance" &&
        !selectedVehicleIds.some(
          (id) => String(id) === String(vehicle.resource_id || vehicle.id),
        ) &&
        !findResourceConflict(vehicle),
    )
    .sort((left, right) =>
      String(left.name || "").localeCompare(String(right.name || "")),
    );
  const alternativeFacilities =
    conflict || submitAlternatives.length > 0
      ? findAvailableAlternativeResources({
          resources: availableFacilities,
          bookings,
          selectedResourceIds: selectedFacilityIds,
          startDate: formData.start_date,
          endDate: formData.end_date,
          startTime: formData.start_time,
          endTime: formData.end_time,
        })
      : [];
  const serverAlternativeFacilities = submitAlternatives
    .map((alternative) =>
      availableFacilities.find(
        (facility) =>
          String(facility.resource_id || facility.id) ===
          String(alternative.resource_id || alternative.id),
      ),
    )
    .filter(Boolean);
  const suggestedFacilities = [
    ...alternativeFacilities,
    ...serverAlternativeFacilities,
  ].filter(
    (facility, index, facilities) =>
      facilities.findIndex(
        (other) =>
          String(other.resource_id || other.id) ===
          String(facility.resource_id || facility.id),
      ) === index,
  );
  const conflictTimeSuggestions = [];
  if (conflict && requestedStart !== null && requestedEnd > requestedStart) {
    const duration = requestedEnd - requestedStart;
    const busyIntervals = [];
    let hasInvalidBookingTime = false;

    bookings.forEach((booking) => {
      if (!isApprovedStatus(booking.status)) {
        return;
      }

      const matchingFacilities = facilitiesInRequest.filter((facility) =>
        isMatch(booking, facility.resource_id || facility.id),
      );
      if (matchingFacilities.length === 0) return;
      const bookingStart = toDateTimeMins(booking.start_date, booking.start_time);
      const bookingEnd = toDateTimeMins(
        booking.end_date || booking.start_date,
        booking.end_time,
        true,
      );
      if (bookingStart === null || bookingEnd === null) {
        hasInvalidBookingTime = true;
        return;
      }
      matchingFacilities.forEach((facility) => {
        const bufferMinutes = Math.max(0, Number(facility.buffer_minutes ?? 30));
        busyIntervals.push([
          bookingStart - bufferMinutes,
          bookingEnd + bufferMinutes,
        ]);
      });
    });

    if (!hasInvalidBookingTime) {
      busyIntervals.sort((left, right) => left[0] - right[0]);
      const isAvailable = (start, end) =>
        !busyIntervals.some(
          ([busyStart, busyEnd]) => start < busyEnd && end > busyStart,
        );
      const toSuggestionDateTime = (minutes) =>
        new Date(minutes * 60000).toISOString().replace("T", " ").slice(0, 19);
      const addSuggestion = (start, label) => {
        conflictTimeSuggestions.push({
          start_time: toSuggestionDateTime(start),
          end_time: toSuggestionDateTime(start + duration),
          label,
        });
      };

      const conflictEnd = toDateTimeMins(
        conflict.end_date || conflict.start_date,
        conflict.end_time,
        true,
      );
      const requestedDayEnd =
        Math.floor(requestedStart / (24 * 60)) * 24 * 60 + 24 * 60;
      let sameDayStart = Math.max(
        requestedStart,
        conflictEnd + BUFFER_MINUTES,
      );

      while (sameDayStart + duration <= requestedDayEnd) {
        if (isAvailable(sameDayStart, sameDayStart + duration)) {
          addSuggestion(sameDayStart, "Same date, later time");
          break;
        }
        const overlappingInterval = busyIntervals.find(
          ([busyStart, busyEnd]) =>
            sameDayStart < busyEnd && sameDayStart + duration > busyStart,
        );
        if (!overlappingInterval) break;
        sameDayStart = Math.max(sameDayStart + 1, overlappingInterval[1]);
      }

      for (let dayOffset = 1; dayOffset <= 365; dayOffset += 1) {
        const candidateStart = requestedStart + dayOffset * 24 * 60;
        if (isAvailable(candidateStart, candidateStart + duration)) {
          addSuggestion(candidateStart, "Another day, same time");
          break;
        }
      }
    }
  }
  const update = (field, value) => {
    setSubmitError(null);
    setSubmitAlternatives([]);
    setSubmitRecommendations([]);
    setReallocationPlan(null);
    setReallocationChoices({});
    setReallocationSubmission(null);
    setReallocationDialogOpen(false);
    setRelocationMonth("");
    setReallocationNotice("");
    setFormData((prev) => ({ ...prev, [field]: value }));
  };

  const handleSubmissionError = (error, submittedFields = null) => {
    const reallocationState = createSpecialEventReallocationState(error);
    if (reallocationState && isSuperAdmin) {
      setReallocationPlan(reallocationState.plan);
      setReallocationChoices(reallocationState.choices);
      setReallocationSubmission(submittedFields);
      setRelocationMonth(reallocationState.relocationMonth);
      setReallocationNotice(reallocationState.notice);
      setReallocationDialogOpen(true);
      setSubmitError(null);
      setSubmitAlternatives([]);
      setSubmitRecommendations([]);
      return;
    }

    setReallocationPlan(null);
    setReallocationChoices({});
    setReallocationSubmission(null);
    setReallocationDialogOpen(false);
    setReallocationNotice("");
    if (error?.type === "conflict") {
      setSubmitError(error.message);
      setSubmitAlternatives(error.alternatives || []);
      setSuggestedSlots(error.suggestions || []);
      setSubmitRecommendations(error.recommendations || []);
      return;
    }

    setSubmitError(error?.message || "Failed to submit booking request.");
    setSubmitAlternatives(error?.alternatives || []);
    setSuggestedSlots(error?.suggestions || []);
    setSubmitRecommendations(error?.recommendations || []);
  };

  const refreshReallocationCandidates = async (month) => {
    setRelocationMonth(month);
    setReallocationNotice("");
    setRefreshingReallocation(true);
    try {
      const { data } = await api.previewSpecialEventReallocation({
        ...reallocationSubmission,
        special_event_override_reason: specialEventOverrideReason.trim(),
        special_event_relocation_month: month,
      });
      if (data?.needs_reallocation) {
        setReallocationPlan(data);
        setReallocationChoices({});
        setReallocationNotice("");
      } else {
        setReallocationPlan((current) => ({
          ...current,
          relocation_month: month,
          affected_special_events: [],
          can_proceed: false,
          message: data?.message || "The booking time is now available.",
        }));
        setReallocationChoices({});
        setReallocationNotice(
          data?.message || "The booking time is now available.",
        );
      }
    } catch (error) {
      const data = error?.response?.data || {};
      if (data.needs_reallocation) {
        setReallocationPlan(data);
        setReallocationChoices({});
        setReallocationNotice("");
      } else {
        setRelocationMonth(reallocationPlan?.relocation_month || "");
        setReallocationNotice(
          data.errors?.special_event_relocation_month?.[0] ||
            data.message ||
            "Could not refresh relocation candidates.",
        );
      }
    } finally {
      setRefreshingReallocation(false);
    }
  };

  const selectPriorityCategory = (category) => {
    update("priority_category_id", category.id);
  };

  const submitRecommendation = (recommendation) => {
    const resource = recommendation.resource || recommendation;
    const selected = availableFacilities.find(
      (facility) =>
        String(facility.resource_id || facility.id) ===
        String(resource.resource_id || resource.id),
    );
    if (!selected) return;
    setReallocationPlan(null);
    setReallocationChoices({});
    setReallocationSubmission(null);

    const parseSuggestion = (value) => {
      const match = String(value || "").match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/);
      return match ? { date: match[1], time: match[2] } : null;
    };
    const suggestedStart = parseSuggestion(recommendation.start_time);
    const suggestedEnd = parseSuggestion(recommendation.end_time);
    const payload = {
      item_id: selected.resource_id || selected.id,
      type: "facility",
      ...formData,
      ...(isSuperAdmin
        ? { special_event_override_reason: specialEventOverrideReason.trim() }
        : {}),
      full_name: `${formData.first_name}${formData.middle_name ? " " + formData.middle_name : ""} ${formData.last_name}`.trim(),
      start_date: recommendation.start_date || suggestedStart?.date || formData.start_date,
      end_date: recommendation.end_date || suggestedEnd?.date || formData.end_date,
      start_time: suggestedStart?.time || recommendation.start_time || formData.start_time,
      end_time: suggestedEnd?.time || recommendation.end_time || formData.end_time,
    };

    setSubmitting(true);
    setSubmitError(null);
    Promise.resolve(onSubmit(payload))
      .then(handleBookingAccepted)
      .catch((error) => handleSubmissionError(error, payload))
      .finally(() => setSubmitting(false));
  };

  // Apply a suggested slot to the form
  const applySlot = (slot) => {
    const parseSuggestion = (value) => {
      const match = String(value || "").match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/);
      return match ? { date: match[1], time: match[2] } : null;
    };
    const start = parseSuggestion(slot.start_time);
    const end = parseSuggestion(slot.end_time);
    setSubmitError(null);
    setFormData((prev) => ({
      ...prev,
      ...(start ? { start_date: start.date, start_time: start.time } : { start_time: slot.start_time }),
      ...(end ? { end_date: end.date, end_time: end.time } : { end_time: slot.end_time }),
      start_time_changed: true,
    }));
    setSuggestedSlots([]);
  };

  // Format minutes to "h:MM AM/PM" for display
  const formatSlotLabel = (start, end) => {
    const fmt = (t) => {
      const m = String(t || "").match(/(\d{1,2}):(\d{2})/i);
      if (!m) return t;
      let h = Number(m[1]);
      const min = m[2];
      const ap = h < 12 ? "AM" : "PM";
      if (h > 12) h -= 12;
      if (h === 0) h = 12;
      const date = String(t || "").match(/^(\d{4}-\d{2}-\d{2})[ T]/)?.[1];
      return `${date ? `${date} ` : ""}${h}:${min} ${ap}`;
    };
    return `${fmt(start)} – ${fmt(end)}`;
  };

  const getDaysInMonth = (year, month) =>
    new Date(year, month + 1, 0).getDate();
  const getFirstDayOfMonth = (year, month) => new Date(year, month, 1).getDay();

  const handlePrevMonth = () =>
    setCurrentMonthDate(
      new Date(
        currentMonthDate.getFullYear(),
        currentMonthDate.getMonth() - 1,
        1,
      ),
    );
  const handleNextMonth = () =>
    setCurrentMonthDate(
      new Date(
        currentMonthDate.getFullYear(),
        currentMonthDate.getMonth() + 1,
        1,
      ),
    );

  const handleDateClick = (dateString) => {
    if (dateString < minimumBookingDate) return;

    if (!formData.start_date || (formData.start_date && formData.end_date)) {
      update("start_date", dateString);
      update("end_date", "");
    } else if (formData.start_date && !formData.end_date) {
      if (dateString < formData.start_date) {
        update("start_date", dateString);
      } else {
        update("end_date", dateString);
      }
    }
  };

  const renderCalendarGrid = () => {
    const year = currentMonthDate.getFullYear();
    const month = currentMonthDate.getMonth();
    const daysInMonth = getDaysInMonth(year, month);
    const firstDay = getFirstDayOfMonth(year, month);

    const monthNames = [
      "January",
      "February",
      "March",
      "April",
      "May",
      "June",
      "July",
      "August",
      "September",
      "October",
      "November",
      "December",
    ];

    const days = [];
    for (let i = 0; i < firstDay; i++) {
      days.push(<div key={`empty-${i}`} className="h-6 w-6" />);
    }

    for (let day = 1; day <= daysInMonth; day++) {
      const formattedDay = String(day).padStart(2, "0");
      const formattedMonth = String(month + 1).padStart(2, "0");
      const dateString = `${year}-${formattedMonth}-${formattedDay}`;
      const isPastDate = dateString < minimumBookingDate;

      const isStart = formData.start_date === dateString;
      const isEnd = formData.end_date === dateString;
      const isInRange =
        formData.start_date &&
        formData.end_date &&
        dateString > formData.start_date &&
        dateString < formData.end_date;

      let cellStyles =
        "relative h-5 w-5 rounded-full flex items-center justify-center text-[10px] font-medium transition cursor-pointer ";
      if (isStart || isEnd) {
        cellStyles += "bg-brand text-white font-bold shadow-sm";
      } else if (isInRange) {
        cellStyles += "bg-brand/10 text-brand-dark rounded-none";
      } else {
        cellStyles += "text-ink hover:bg-paper";
      }

      const st = dayStatus[dateString];

      days.push(
        <button
          key={dateString}
          type="button"
          disabled={isPastDate}
          onClick={() => handleDateClick(dateString)}
          className={`${cellStyles}${isPastDate ? " cursor-not-allowed text-slate-300 hover:bg-transparent" : ""}`}>
          {day}
          {st && (
            <span className="absolute bottom-[1px] left-1/2 flex -translate-x-1/2 items-center gap-0.5">
              {st.specialEvent && (
                <span
                  className="h-1 w-1 rounded-full bg-purple-600 ring-1 ring-white"
                  title="Special event"
                />
              )}
              {st.approved && (
                <span className="h-1 w-1 rounded-full bg-blue-500 ring-1 ring-white" />
              )}
              {st.pending && (
                <span className="h-1 w-1 rounded-full bg-amber-500 ring-1 ring-white" />
              )}
            </span>
          )}
        </button>,
      );
    }

    return (
      <div className="rounded-lg border border-line bg-white p-2 shadow-sm">
        <div className="mb-2 flex items-center justify-between">
          <button
            type="button"
            onClick={handlePrevMonth}
            className="rounded-md p-0.5 text-steel transition hover:bg-paper hover:text-ink">
            <ChevronLeft size={14} />
          </button>
          <h3 className="text-[12.5px] font-semibold text-brand">
            {monthNames[month]} {year}
          </h3>
          <button
            type="button"
            onClick={handleNextMonth}
            className="rounded-md p-0.5 text-steel transition hover:bg-paper hover:text-ink">
            <ChevronRight size={14} />
          </button>
        </div>
        <div className="mb-0.5 grid grid-cols-7 border-b border-line pb-0.5 text-center text-[9px] font-semibold text-steel">
          <span>S</span>
          <span>M</span>
          <span>T</span>
          <span>W</span>
          <span>T</span>
          <span>F</span>
          <span>S</span>
        </div>
        <div className="grid grid-cols-7 justify-items-center gap-y-0.5">
          {days}
        </div>
        <div className="mt-1 flex items-center justify-center gap-3 border-t border-line pt-1 text-[9.5px] text-steel">
          <span className="flex items-center gap-1.5">
            <span className="h-1.5 w-1.5 rounded-full bg-blue-500" />{" "}
            Approved
          </span>
          <span className="flex items-center gap-1.5">
            <span className="h-1.5 w-1.5 rounded-full bg-amber-500" /> Pending
          </span>
          <span className="flex items-center gap-1.5">
            <span className="h-1.5 w-1.5 rounded-full bg-purple-600" />{" "}
            Special event
          </span>
        </div>
      </div>
    );
  };

  const canSubmit =
    formData.start_date &&
    formData.start_date >= minimumBookingDate &&
    formData.end_date &&
    formData.end_date >= minimumBookingDate &&
    selectedPriorityCategory &&
    (formData.first_name.trim() || formData.last_name.trim()) &&
    formData.cell_number.length === 11 &&
    formData.email &&
    formData.address.trim() &&
    (!selectedVehicles.length || formData.destination.trim()) &&
    (!isSuperAdmin || specialEventOverrideReason.trim()) &&
    !capacityConflictFacility &&
    !conflictVehicle &&
    !selectedVehicles.some(
      (vehicle) =>
        !Number.isInteger(vehicle.duration_minutes) ||
        vehicle.duration_minutes < 1 ||
        vehicle.duration_minutes > (bookingDurationMinutes ?? 0),
    );

  const handleAddFacility = (id) => {
    const facility = availableFacilitiesForSelection.find(
      (item) => String(item.resource_id || item.id) === String(id),
    );
    if (!facility) return;

    setSelectedFacilities((current) => [...current, facility]);
    setFacilityToAdd("");
    setShowFacilityPicker(false);
  };

  const handleAddVehicle = (id) => {
    const vehicle = vehiclesForAddition.find(
      (item) => String(item.resource_id || item.id) === String(id),
    );
    if (!vehicle) return;

    const durationMinutes = bookingDurationMinutes ?? 60;
    const durationUnit = durationMinutes % 60 === 0 ? "hours" : "minutes";
    setSelectedVehicles((current) => [
      ...current,
      {
        ...vehicle,
        duration_minutes: durationMinutes,
        duration_value:
          durationUnit === "hours" ? durationMinutes / 60 : durationMinutes,
        duration_unit: durationUnit,
      },
    ]);
    setVehicleToAdd("");
    setShowVehiclePicker(false);
  };

  const updateVehicleDuration = (id, value, unit) => {
    setSelectedVehicles((current) =>
      current.map((vehicle) => {
        if (String(vehicle.resource_id || vehicle.id) !== String(id)) {
          return vehicle;
        }

        const durationUnit = unit || vehicle.duration_unit;
        const durationValue =
          unit && unit !== vehicle.duration_unit
            ? vehicle.duration_minutes /
              (durationUnit === "hours" ? 60 : 1)
            : Number(value);
        const isValidDuration =
          Number.isFinite(durationValue) &&
          durationValue > 0 &&
          Number.isInteger(durationValue * (durationUnit === "hours" ? 60 : 1));

        return {
          ...vehicle,
          duration_value: isValidDuration ? durationValue : "",
          duration_unit: durationUnit,
          duration_minutes: isValidDuration
            ? durationValue * (durationUnit === "hours" ? 60 : 1)
            : null,
        };
      }),
    );
  };

  const handleRemoveFacility = (id) => {
    setSelectedFacilities((current) =>
      current.filter(
        (facility) =>
          String(facility.resource_id || facility.id) !== String(id),
      ),
    );
  };

  const handleRemoveVehicle = (id) => {
    setSelectedVehicles((current) =>
      current.filter(
        (vehicle) => String(vehicle.resource_id || vehicle.id) !== String(id),
      ),
    );
  };

  const handleSubmit = (e, confirmReallocation = false) => {
    e?.preventDefault();
    if (reallocationPlan && !confirmReallocation) {
      setReallocationDialogOpen(true);
      return;
    }
    if (!canSubmit) return;
    setSubmitting(true);
    setSubmitError(null);
    setSubmitAlternatives([]);
    setSubmitRecommendations([]);

    const formatLocalDate = (dateStr) => {
      if (!dateStr) return "";
      const [year, month, day] = dateStr.split("-").map(Number);
      const d = new Date(year, month - 1, day);
      const y = d.getFullYear();
      const m = String(d.getMonth() + 1).padStart(2, "0");
      const dt = String(d.getDate()).padStart(2, "0");
      return `${y}-${m}-${dt}`;
    };

    const fields = {
      resource_id: selectedFacility.resource_id || selectedFacility.id,
      resource_ids: selectedResourceIds,
      vehicle_durations: selectedVehicles.map((vehicle) => ({
        resource_id: vehicle.resource_id || vehicle.id,
        duration_minutes: vehicle.duration_minutes,
      })),
      priority_category_id: formData.priority_category_id,
      activity_title: formData.activity_title.trim(),
      start_date: formatLocalDate(formData.start_date),
      end_date: formatLocalDate(formData.end_date),
      start_time: formData.start_time,
      end_time: formData.end_time,
      full_name: `${formData.first_name}${formData.middle_name ? " " + formData.middle_name : ""} ${formData.last_name}`.trim(),
      cell_number: formData.cell_number,
      email: formData.email,
      address: formData.address,
      destination: formData.destination.trim(),
      attendees: formData.attendees ? Number(formData.attendees) : "",
      ...(isSuperAdmin
        ? { special_event_override_reason: specialEventOverrideReason.trim() }
        : {}),
    };
    const submittedFields = {
      ...(reallocationPlan && reallocationSubmission
        ? reallocationSubmission
        : fields),
      ...(reallocationPlan
        ? { special_event_override_reason: specialEventOverrideReason.trim() }
        : {}),
    };
    const payload = createBookingFormData(submittedFields);
    if (reallocationPlan) {
      appendSpecialEventRelocations(
        payload,
        reallocationPlan,
        reallocationChoices,
        relocationMonth,
      );
    }
    Promise.resolve(onSubmit(payload))
      .then(handleBookingAccepted)
      .catch((error) => handleSubmissionError(error, submittedFields))
      .finally(() => setSubmitting(false));
  };

  return (
    <div
      className="fixed inset-0 z-50 flex items-end justify-center sm:items-center bg-black/50 p-4"
      onClick={handleModalClose}>
      <div
        className="w-[95%] max-w-5xl max-h-[90vh] flex flex-col rounded-2xl bg-white shadow-2xl overflow-hidden"
        onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 flex-shrink-0 bg-white z-10">
          <div>
            <h2 className="text-[15px] font-semibold text-ink">
              Book Facility: {selectedFacility.name}
            </h2>
            <p className="text-[11.5px] capitalize text-steel">
              Type: Facility
            </p>
          </div>
          <button onClick={handleModalClose} className="p-1 text-steel hover:text-ink">
            <X size={18} />
          </button>
        </div>
        <form onSubmit={handleSubmit} className="flex-1 flex flex-col overflow-hidden">
          <div className="flex-1 overflow-y-auto p-6">
            <div className="grid grid-cols-1 gap-6 md:grid-cols-12 md:items-start">
            {/* LEFT: image + details - sticky on desktop */}
            <div className="md:col-span-5 md:sticky md:top-0 space-y-4">
              <div className="relative flex h-40 sm:h-56 w-full items-center justify-center overflow-hidden rounded-lg border border-line bg-slate-100">
                {resourceImages.length > 0 ? (
                  <img
                    src={resourceImages[visibleImageIndex]}
                    alt={`${selectedFacility.name} photo ${visibleImageIndex + 1}`}
                    className="h-full w-full object-contain"
                  />
                ) : (
                  <div className="flex flex-col items-center justify-center gap-2 text-steel">
                    <div className="rounded-lg bg-blue-50 p-2.5 border border-blue-100">
                      <Building2 size={20} className="text-blue-400" />
                    </div>
                    <span className="text-[11px]">No image provided</span>
                  </div>
                )}
                {resourceImages.length > 1 && (
                  <>
                    <button
                      type="button"
                      aria-label="Previous resource photo"
                      onClick={() =>
                        setCurrentImageIndex(
                          (visibleImageIndex - 1 + resourceImages.length) %
                            resourceImages.length,
                        )
                      }
                      className="absolute left-2 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full bg-black/55 text-white hover:bg-black/75">
                      <ChevronLeft size={18} />
                    </button>
                    <button
                      type="button"
                      aria-label="Next resource photo"
                      onClick={() =>
                        setCurrentImageIndex(
                          (visibleImageIndex + 1) % resourceImages.length,
                        )
                      }
                      className="absolute right-2 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-full bg-black/55 text-white hover:bg-black/75">
                      <ChevronRight size={18} />
                    </button>
                    <span className="absolute bottom-2 right-2 rounded-full bg-black/60 px-2 py-0.5 text-[10px] font-medium text-white">
                      {visibleImageIndex + 1} / {resourceImages.length}
                    </span>
                  </>
                )}
              </div>
              <div className="rounded-lg border border-blue-100 bg-blue-50/70 px-4 py-3">
                <p className="text-[10px] font-semibold uppercase tracking-wide text-blue-700">
                  Daily Rate
                </p>
                <p className="mt-0.5 text-[11px] text-blue-900">
                  {facilityEstimates.map(({ facility }) => (
                    <span
                      key={facility.resource_id || facility.id}
                      className="block"
                    >
                      {facility.name}:{" "}
                      <strong>{formatResourcePrice(facility.price_per_day)}</strong>
                      {" "}/ day
                    </span>
                  ))}
                </p>
                <div className="mt-2 border-t border-blue-100 pt-2 text-[11px] text-blue-900">
                  {dailyEstimate ? (
                    <>
                      <p>
                        Duration:{" "}
                        <span className="font-semibold">
                          {dailyEstimate.billableDays} calendar{" "}
                          {dailyEstimate.billableDays === 1 ? "day" : "days"}
                        </span>
                      </p>
                      <p className="text-blue-700">
                        Start and end dates are both counted.
                      </p>
                      <p className="mt-1 flex items-center justify-between border-t border-blue-100 pt-1.5 text-[12px]">
                        <span className="font-semibold">Estimated total</span>
                        <span className="text-sm font-bold">
                          {totalDailyEstimate === null
                            ? "For assessment"
                            : formatResourcePrice(totalDailyEstimate)}
                        </span>
                      </p>
                    </>
                  ) : (
                    <p>Select a valid date range to estimate the total.</p>
                  )}
                </div>
              </div>
              <div className="space-y-2 rounded-lg border border-line bg-paper/50 p-3">
                <h3 className="text-[13px] font-semibold text-ink">
                  Selected Facilities
                </h3>
                <ul className="space-y-1.5">
                  {facilitiesInRequest.map((facility, index) => {
                    const facilityId = facility.resource_id || facility.id;
                    return (
                      <li
                        key={facilityId}
                        className="flex items-center justify-between gap-2 rounded-md border border-line bg-white px-2.5 py-2 text-[12px]"
                      >
                        <span className="min-w-0 truncate font-medium text-ink">
                          {facility.name}
                          {index === 0 && (
                            <span className="ml-1.5 text-[10px] font-normal text-steel">
                              Primary
                            </span>
                          )}
                        </span>
                        {index > 0 && (
                          <button
                            type="button"
                            aria-label={`Remove ${facility.name}`}
                            onClick={() => handleRemoveFacility(facilityId)}
                            className="flex shrink-0 items-center gap-1 text-[11px] text-rose-600 hover:text-rose-800"
                          >
                            <Trash2 size={12} />
                            Remove
                          </button>
                        )}
                      </li>
                    );
                  })}
                </ul>
                <div className="flex flex-wrap gap-2">
                  <button
                    type="button"
                    disabled={
                      !formData.start_date ||
                      !formData.end_date ||
                      !formData.start_time ||
                      !formData.end_time ||
                      !dailyEstimate ||
                      availableFacilitiesForSelection.length === 0
                    }
                    onClick={() => setShowFacilityPicker((visible) => !visible)}
                    className="inline-flex items-center gap-1.5 rounded-md border border-brand/30 bg-white px-3 py-2 text-[11.5px] font-semibold text-brand transition hover:border-brand hover:bg-brand/5 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    <Plus size={14} />
                    Add Facility
                  </button>
                  <button
                    type="button"
                    disabled={
                      !formData.start_date ||
                      !formData.end_date ||
                      !formData.start_time ||
                      !formData.end_time ||
                      vehiclesForAddition.length === 0
                    }
                    onClick={() => setShowVehiclePicker((visible) => !visible)}
                    className="inline-flex items-center gap-1.5 rounded-md border border-brand/30 bg-white px-3 py-2 text-[11.5px] font-semibold text-brand transition hover:border-brand hover:bg-brand/5 disabled:cursor-not-allowed disabled:opacity-50"
                  >
                    <Plus size={14} />
                    Add Vehicle
                  </button>
                </div>
                {showFacilityPicker && (
                  <select
                    autoFocus
                    value={facilityToAdd}
                    onChange={(event) => handleAddFacility(event.target.value)}
                    className="w-full rounded-md border border-line bg-white px-2.5 py-2 text-[11.5px] outline-none focus:border-brand"
                    aria-label="Select an available facility"
                  >
                    <option value="">Select an available facility</option>
                    {availableFacilitiesForSelection.map((facility) => (
                      <option
                        key={facility.resource_id || facility.id}
                        value={facility.resource_id || facility.id}
                      >
                        {facility.name}
                      </option>
                    ))}
                  </select>
                )}
                {showVehiclePicker && (
                  <select
                    autoFocus
                    value={vehicleToAdd}
                    onChange={(event) => handleAddVehicle(event.target.value)}
                    className="w-full rounded-md border border-line bg-white px-2.5 py-2 text-[11.5px] outline-none focus:border-brand"
                    aria-label="Select a vehicle to book"
                  >
                    <option value="">Select a vehicle</option>
                    {vehiclesForAddition.map((vehicle) => (
                      <option
                        key={vehicle.resource_id || vehicle.id}
                        value={vehicle.resource_id || vehicle.id}
                      >
                        {vehicle.name}
                      </option>
                    ))}
                  </select>
                )}
                {selectedVehicles.length > 0 && (
                  <div className="space-y-1.5">
                    <h4 className="text-[11px] font-semibold text-ink">
                      Selected Vehicles
                    </h4>
                    {selectedVehicles.map((vehicle) => {
                      const vehicleId = vehicle.resource_id || vehicle.id;
                      return (
                        <div
                          key={vehicleId}
                          className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-line bg-white px-2.5 py-2 text-[12px]"
                        >
                          <span className="min-w-0 flex-1 truncate font-medium text-ink">
                            {vehicle.name}
                            <span className="ml-1.5 text-[10px] font-normal text-steel">
                              {formatResourcePrice(vehicle.price_per_hour)} / hour
                              {Number.isInteger(vehicle.duration_minutes) &&
                                vehicle.price_per_hour != null &&
                                Number.isFinite(Number(vehicle.price_per_hour)) && (
                                  <span className="ml-1">
                                    · Est.{" "}
                                    {formatResourcePrice(
                                      Math.ceil(vehicle.duration_minutes / 60) *
                                        Number(vehicle.price_per_hour),
                                    )}
                                  </span>
                                )}
                            </span>
                          </span>
                          <div className="flex shrink-0 items-center gap-1.5">
                            <button
                              type="button"
                              aria-label={`Remove ${vehicle.name}`}
                              onClick={() => handleRemoveVehicle(vehicleId)}
                              className="flex items-center gap-1 text-[11px] text-rose-600 hover:text-rose-800"
                            >
                              <Trash2 size={12} />
                              Remove
                            </button>
                            <label className="flex items-center gap-1 text-[10px] text-steel">
                              <span className="sr-only">
                                Rental duration for {vehicle.name}
                              </span>
                              <input
                                aria-label={`Rental duration for ${vehicle.name}`}
                                type="number"
                                min="1"
                                max={vehicle.duration_unit === "hours"
                                  ? (bookingDurationMinutes ?? 0) / 60
                                  : bookingDurationMinutes ?? undefined}
                                step={vehicle.duration_unit === "hours" ? "0.25" : "1"}
                                value={vehicle.duration_value}
                                onChange={(event) =>
                                  updateVehicleDuration(
                                    vehicleId,
                                    event.target.value,
                                  )
                                }
                                className="w-12 rounded border border-line px-1.5 py-1 text-center text-[11px] text-ink"
                              />
                              <select
                                aria-label={`Rental duration unit for ${vehicle.name}`}
                                value={vehicle.duration_unit}
                                onChange={(event) =>
                                  updateVehicleDuration(
                                    vehicleId,
                                    vehicle.duration_value,
                                    event.target.value,
                                  )
                                }
                                className="rounded border border-line bg-white px-1 py-1 text-[11px] text-ink"
                              >
                                <option value="minutes">min</option>
                                <option value="hours">hours</option>
                              </select>
                            </label>
                          </div>
                        </div>
                      );
                    })}
                    {selectedVehicles.some(
                      (vehicle) =>
                        !Number.isInteger(vehicle.duration_minutes) ||
                        vehicle.duration_minutes < 1 ||
                        vehicle.duration_minutes >
                          (bookingDurationMinutes ?? 0),
                    ) && (
                      <p className="text-[10.5px] text-rose-600">
                        Rental duration must be at least one minute and cannot exceed the selected booking time.
                      </p>
                    )}
                    {conflictVehicle && (
                      <p className="text-[10.5px] text-rose-600">
                        {conflictVehicle.name} is unavailable for the selected schedule.
                      </p>
                    )}
                  </div>
                )}
                {!formData.start_date || !formData.end_date ? (
                  <p className="text-[10.5px] text-steel">
                    Choose dates to see facilities available for this schedule.
                  </p>
                ) : availableFacilitiesForSelection.length === 0 ? (
                  <p className="text-[10.5px] text-steel">
                    No other facilities are available for this schedule.
                  </p>
                ) : null}
              </div>
              <div className="space-y-1.5 rounded-lg border border-line bg-paper/50 p-3">
                <h3 className="text-[13px] font-semibold text-ink">
                  {selectedFacility.name}
                </h3>
                <p className="text-[12px] text-steel">
                  Capacity:{" "}
                  <span className="font-medium text-ink">
                    {selectedFacility.capacity || "—"}
                  </span>
                </p>
                {selectedFacility.description && selectedFacility.description !== "N/A" && (
                  <p className="line-clamp-2 text-[11.5px] leading-relaxed text-steel">
                    {selectedFacility.description}
                  </p>
                )}
              </div>
              {facilityInclusions.length > 0 && (
                <div className="rounded-lg border border-line bg-white p-3">
                  <h3 className="mb-2 text-[12px] font-semibold text-ink">
                    What's Included
                  </h3>
                  <ul className="space-y-1.5">
                    {facilityInclusions.map((inclusion, index) => (
                      <li
                        key={`${inclusion}-${index}`}
                        className="flex items-start gap-2 text-[11.5px] text-steel">
                        <CheckCircle2
                          size={14}
                          className="mt-0.5 shrink-0 text-emerald-600"
                          aria-hidden="true"
                        />
                        <span>{inclusion}</span>
                      </li>
                    ))}
                  </ul>
                </div>
              )}
              <div className="space-y-3 rounded-lg border border-line bg-white p-3">
                <label className="mb-1 flex items-center gap-1.5 text-[12px] font-medium text-ink">
                  <MapPin size={13} className="text-brand" /> Purpose Category
                </label>
                <PriorityCategoryPicker
                  categories={priorityCategories}
                  value={formData.priority_category_id}
                  onChange={selectPriorityCategory}
                  loading={priorityCategoriesLoading}
                  error={priorityCategoriesError}
                  onRetry={() =>
                    setPriorityCategoriesRetryKey((current) => current + 1)
                  }
                />
                {isSuperAdmin && (
                  <div>
                    <label className="mb-1 block text-[12px] font-medium text-ink">
                      Override reason <span className="text-red-500">*</span>
                    </label>
                    <textarea
                      required
                      maxLength={200}
                      rows={2}
                      value={specialEventOverrideReason}
                      onChange={(event) => {
                        setSpecialEventOverrideReason(event.target.value);
                        setReallocationPlan(null);
                        setReallocationChoices({});
                      }}
                      placeholder="Briefly explain why this booking must take the special event's slot"
                      className="w-full resize-y rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                    />
                    <p className="mt-0.5 text-[10px] text-steel">
                      Required for super-admin bookings; saved in the audit log.
                    </p>
                  </div>
                )}
                <div>
                  <label className="mb-1 block text-[12px] font-medium text-ink">
                    Activity title <span className="font-normal text-steel">(optional)</span>
                  </label>
                  <input
                    type="text"
                    maxLength={255}
                    placeholder="Short title shown with the booking"
                    value={formData.activity_title}
                    onChange={(event) => update("activity_title", event.target.value)}
                    className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                  />
                </div>
              </div>
            </div>
            {/* RIGHT: calendar + form */}
            <div className="md:col-span-7 space-y-3.5">
              <div>
                <label className="mb-1 flex items-center gap-1.5 text-[12.5px] font-semibold text-ink">
                  <CalendarIcon size={14} className="text-brand" /> Select Date
                  Range & Time
                </label>
                {renderCalendarGrid()}
                <p className="mt-1 text-[10.5px] text-steel">
                  Past dates are unavailable. Select today or a future date.
                </p>
                <div className="mt-2 grid grid-cols-2 gap-2 rounded-md border border-line bg-paper p-2 text-[11px]">
                  <div>
                    <span className="mb-0.5 block text-steel">Start:</span>
                    <span className="block font-semibold text-ink">
                      {formData.start_date || "Select start"}
                    </span>
                    <input
                      type="time"
                      value={formData.start_time}
                      onChange={(e) => update("start_time", e.target.value)}
                      className="mt-1 w-full rounded border border-line bg-white px-1.5 py-0.5 text-[11px] outline-none focus:border-brand"
                    />
                  </div>
                  <div>
                    <span className="mb-0.5 block text-steel">End:</span>
                    <span className="block font-semibold text-ink">
                      {formData.end_date || "Select end"}
                    </span>
                    <input
                      type="time"
                      value={formData.end_time}
                      onChange={(e) => update("end_time", e.target.value)}
                      className="mt-1 w-full rounded border border-line bg-white px-1.5 py-0.5 text-[11px] outline-none focus:border-brand"
                    />
                  </div>
                </div>
              </div>
              <div className="grid grid-cols-2 gap-2">
                <div className="grid grid-cols-3 gap-2">
                  <div>
                    <label className="mb-1 flex items-center gap-1 text-[11px] font-medium text-ink">
                      <User size={13} className="text-brand" />
                      <span className="whitespace-nowrap">
                        First Name <span className="text-red-500">*</span>
                      </span>
                    </label>
                    <input
                      type="text"
                      required
                      placeholder="Juan"
                      value={formData.first_name}
                      onChange={(e) => update("first_name", e.target.value)}
                      className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                    />
                  </div>
                  <div>
                    <label className="mb-1 block text-[12px] font-medium text-ink">
                      Middle Name
                    </label>
                    <input
                      type="text"
                      placeholder="M (initial)"
                      value={formData.middle_name}
                      onChange={(e) => update("middle_name", e.target.value)}
                      className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                    />
                  </div>
                  <div>
                    <label className="mb-1 block text-[12px] font-medium text-ink">
                      Last Name <span className="text-red-500">*</span>
                    </label>
                    <input
                      type="text"
                      required
                      placeholder="Cruz"
                      value={formData.last_name}
                      onChange={(e) => update("last_name", e.target.value)}
                      className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                    />
                  </div>
                </div>
                <div>
                  <label className="mb-1 flex items-center gap-1 text-[12px] font-medium text-ink">
                    <Phone size={13} className="text-brand" />
                    <span className="whitespace-nowrap">
                      Cell Number <span className="text-red-500">*</span>
                    </span>
                  </label>
                  <input
                    type="tel"
                    required
                    maxLength={11}
                    placeholder="09123456789"
                    value={formData.cell_number}
                    onChange={(e) => {
                      const value = e.target.value
                        .replace(/\D/g, "")
                        .slice(0, 11);
                      update("cell_number", value);
                    }}
                    className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                  />
                </div>
                <div>
                  <label className="mb-1 flex items-center gap-1.5 text-[12px] font-medium text-ink">
                    <Mail size={13} className="text-brand" /> Email
                  </label>
                  <input
                    type="email"
                    required
                    placeholder="e.g., juan.cruz@example.com"
                    value={formData.email || ""}
                    onChange={(e) => update("email", e.target.value)}
                    className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                  />
                </div>
                <div>
                  <label className="mb-1 flex items-center gap-1.5 text-[12px] font-medium text-ink">
                    <Home size={13} className="text-brand" />
                    <span className="whitespace-nowrap">
                      Address <span className="text-red-500">*</span>
                    </span>
                  </label>
                  <input
                    type="text"
                    required
                    placeholder="123 Street Name, City"
                    value={formData.address}
                    onChange={(e) => update("address", e.target.value)}
                    className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                  />
                </div>
                {selectedVehicles.length > 0 && (
                  <div className="col-span-2">
                    <label className="mb-1 flex items-center gap-1.5 text-[12px] font-medium text-ink">
                      <MapPin size={13} className="text-brand" />
                      Vehicle Destination <span className="text-red-500">*</span>
                    </label>
                    <input
                      type="text"
                      required
                      placeholder="Where will the vehicle travel?"
                      value={formData.destination}
                      onChange={(e) => update("destination", e.target.value)}
                      className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                    />
                  </div>
                )}
              </div>
              {/* Attendees */}
              <div>
                <label className="mb-1 flex items-center gap-1.5 text-[12px] font-medium text-ink">
                  <User size={13} className="text-brand" /> Expected
                  Attendees
                </label>
                <input
                  type="number"
                  min="1"
                  placeholder="e.g., 25"
                  value={formData.attendees}
                  onChange={(e) => update("attendees", e.target.value)}
                  className="w-full rounded-md border border-line px-3 py-1.5 text-[12.5px] outline-none focus:border-brand"
                />
                {selectedFacility?.capacity && (
                  <p className="mt-0.5 text-[10.5px] text-steel">
                    Facility capacity: {selectedFacility.capacity}
                  </p>
                )}
                {formData.attendees &&
                  capacityConflictFacility && (
                  <p className="mt-0.5 text-[10.5px] text-rose-600">
                    Expected attendees exceed {capacityConflictFacility.name}'s
                    capacity. Remove it or choose a larger facility.
                  </p>
                )}
            </div>
          </div>
          {/* Close grid + scroll body, open fixed footer */}
          </div>
          </div>
          <div className="flex flex-wrap items-end justify-end gap-3 px-6 py-4 border-t border-gray-200 flex-shrink-0 bg-white z-10">
            {shouldShowBookingConflict(conflict, isSuperAdmin, reallocationPlan) && (
              <div className="mr-auto mb-2 w-full sm:mb-0 sm:w-auto sm:max-w-[70%]">
                <div className="rounded-lg border border-status-rejected/30 bg-status-rejected/5 px-3 py-2.5">
                  <div className="flex items-center justify-between gap-3">
                    <p className="flex items-center gap-1.5 text-[11.5px] font-semibold text-status-rejected">
                      <Clock size={13} />
                      Resource Unavailable
                    </p>
                    <button
                      type="button"
                      aria-expanded={!conflictDetailsHidden}
                      onClick={() => setConflictDetailsHidden((hidden) => !hidden)}
                      className="shrink-0 text-[10.5px] font-medium text-status-rejected underline underline-offset-2 hover:text-red-800"
                    >
                      {conflictDetailsHidden ? "Show details" : "Hide details"}
                    </button>
                  </div>
                  <div hidden={conflictDetailsHidden}>
                  <p className="mt-0.5 text-[11px] text-steel">
                    A confirmed booking holds {conflictFacility?.name || "this facility"} from{" "}
                    <span className="font-medium text-ink">{conflict.start_date}</span> to{" "}
                    <span className="font-medium text-ink">{conflict.end_date}</span>
                    {conflict.start_time && conflict.end_time && (
                      <span className="block">
                        ({formatSlotLabel(conflict.start_time, conflict.end_time)})
                      </span>
                    )}
                  </p>
                  <p className="mt-0.5 text-[10.5px] text-steel">
                    A {BUFFER_MINUTES}-minute buffer is enforced around each
                    booking for turnaround and preparation.
                  </p>
                  {(conflict.purpose || conflict.full_name) && (
                    <p className="mt-0.5 text-[10.5px] text-steel">
                      {conflict.full_name && <span>Booked by: {conflict.full_name}</span>}
                      {conflict.purpose && (
                        <span className="block">Purpose: {conflict.purpose}</span>
                      )}
                    </p>
                  )}
                  <div className="mt-2 border-t border-status-rejected/15 pt-2">
                    {submitRecommendations.length > 0 && (
                      <div className="mb-2">
                        <p className="text-[10.5px] font-semibold text-ink">
                          Choose an available option to confirm this booking
                        </p>
                        <div className="mt-1 flex flex-wrap gap-1.5">
                          {submitRecommendations.map((recommendation, index) => (
                            <button
                              key={`${recommendation.resource?.resource_id}-${recommendation.start_date}-${recommendation.start_time}-${index}`}
                              type="button"
                              disabled={submitting}
                              onClick={() => submitRecommendation(recommendation)}
                              className="rounded-full border border-blue-200 bg-white px-2.5 py-1 text-[10.5px] font-medium text-blue-700 transition hover:border-blue-400 hover:bg-blue-50 disabled:opacity-50"
                            >
                              {recommendation.resource?.name || "Selected resource"} · {recommendation.start_date}
                              {recommendation.start_time
                                ? `, ${formatSlotLabel(recommendation.start_time, recommendation.end_time)}`
                                : ""}
                            </button>
                          ))}
                        </div>
                        <p className="mt-1 text-[10px] text-steel">
                          Availability is checked again before the booking is saved.
                        </p>
                      </div>
                    )}
                    <p className="text-[10.5px] font-semibold text-ink">
                      Suggested dates and times
                    </p>
                    {!submitRecommendations.length && conflictTimeSuggestions.length > 0 ? (
                      <>
                        <div className="mt-1 flex flex-wrap gap-1.5">
                          {conflictTimeSuggestions.map((slot) => (
                            <button
                              key={`${slot.start_time}-${slot.end_time}`}
                              type="button"
                              onClick={() => submitRecommendation({
                                ...slot,
                                resource: selectedFacility,
                              })}
                              className="rounded-full border border-blue-200 bg-white px-2.5 py-1 text-[10.5px] font-medium text-blue-700 transition hover:border-blue-400 hover:bg-blue-50"
                            >
                              {slot.label}: {formatSlotLabel(slot.start_time, slot.end_time)}
                            </button>
                          ))}
                        </div>
                        <p className="mt-1 text-[10px] text-steel">
                          Select a suggestion to update the booking dates and times.
                          Availability is rechecked when you submit.
                        </p>
                      </>
                    ) : (
                      <p className="mt-0.5 text-[10px] text-steel">
                        No alternative date and time was found within the next year.
                      </p>
                    )}
                  </div>
                  {!submitRecommendations.length && suggestedFacilities.length > 0 && (
                    <div className="mt-2 border-t border-status-rejected/15 pt-2">
                      <p className="text-[10.5px] font-semibold text-ink">
                        Other available facilities for the same dates and times
                      </p>
                      <div className="mt-1 flex flex-wrap gap-1.5">
                        {suggestedFacilities.map((facility) => (
                          <button
                            key={facility.resource_id || facility.id}
                            type="button"
                            onClick={() => submitRecommendation({
                              resource: facility,
                              start_date: formData.start_date,
                              end_date: formData.end_date,
                              start_time: formData.start_time,
                              end_time: formData.end_time,
                            })}
                            className="rounded-full border border-blue-200 bg-white px-2.5 py-1 text-[10.5px] font-medium text-blue-700 transition hover:border-blue-400 hover:bg-blue-50"
                          >
                            Use {facility.name}
                          </button>
                        ))}
                      </div>
                      <p className="mt-1 text-[10px] text-steel">
                        Suggestions match the facility type and are checked for
                        availability at the requested time.
                      </p>
                    </div>
                  )}
                    </div>
                </div>
              </div>
            )}
            {suggestedSlots.length > 0 && !conflict && (
              <div className="mr-auto mb-2 w-full sm:mb-0 sm:w-auto sm:max-w-[70%]">
                <p className="mb-1 flex items-center gap-1.5 text-[11px] font-medium text-ink">
                  <Sparkles size={12} className="text-brand" />
                  Suggested {suggestedSlots.length === 1 ? "available time" : "available times"}
                </p>
                <div className="flex flex-wrap gap-1.5">
                  {suggestedSlots.map((slot, idx) => (
                    <button
                      key={idx}
                      type="button"
                      onClick={() => applySlot(slot)}
                      className="rounded-full border border-line bg-white px-3 py-1.5 text-[11px] font-medium text-ink transition-all hover:border-brand hover:bg-brand/5 hover:text-brand"
                    >
                      {formatSlotLabel(slot.start_time, slot.end_time)}
                    </button>
                  ))}
                </div>
              </div>
            )}
            {loadingSlots && (
              <div className="mr-auto mb-2 w-full sm:mb-0 sm:w-auto sm:max-w-[70%]">
                <p className="text-[11px] text-steel">Checking availability...</p>
              </div>
            )}
            {decisionStatus === "processing" && (
              <p role="status" className="mr-auto mb-2 w-full text-[11px] text-blue-700">
                {decisionMessage || "Checking availability..."}
              </p>
            )}
            {decisionStatus === "confirmed" && (
              <p role="status" className="mr-auto mb-2 w-full text-[11px] font-medium text-green-700">
                {decisionMessage}
              </p>
            )}
            {submitError && (
              <div className="mr-auto mb-2 w-full sm:mb-0 sm:w-auto sm:max-w-[70%]">
                <div className="rounded-lg border border-rose-200/50 bg-rose-50 px-3 py-2.5">
                  <p className="flex items-center gap-1.5 text-[11.5px] font-semibold text-rose-700">
                    <Clock size={13} />
                    {submitError}
                  </p>
                  {!conflict && suggestedFacilities.length > 0 && (
                    <>
                      <p className="mt-1 text-[10.5px] font-medium text-rose-700">
                        Other available facilities for the same dates and times:
                      </p>
                      <div className="mt-1 flex flex-wrap gap-1.5">
                        {suggestedFacilities.map((facility) => (
                          <button
                            key={facility.resource_id || facility.id}
                            type="button"
                            onClick={() => submitRecommendation({
                              resource: facility,
                              start_date: formData.start_date,
                              end_date: formData.end_date,
                              start_time: formData.start_time,
                              end_time: formData.end_time,
                            })}
                            className="rounded-full bg-rose-100 px-2 py-0.5 text-[10px] font-medium text-rose-800 hover:bg-rose-200"
                          >
                            Use {facility.name}
                          </button>
                        ))}
                      </div>
                    </>
                  )}
                </div>
              </div>
            )}
            <div className="ml-auto flex shrink-0 items-center gap-3 self-end">
              <button
                type="button"
                onClick={handleModalClose}
                className="rounded-md border border-line px-4 py-1.5 text-[13px] text-steel hover:bg-paper">
                Cancel
              </button>
              <button
                type={reallocationPlan ? "button" : "submit"}
                onClick={
                  reallocationPlan
                    ? () => setReallocationDialogOpen(true)
                    : undefined
                }
                disabled={!canSubmit || submitting || Boolean(decisionStatus)}
                className="rounded-md bg-brand px-4 py-1.5 text-[12px] font-medium text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50 flex items-center justify-center gap-2"
              >
                {submitting ? (
                  <>
                    <Loader2 size={14} className="animate-spin" />
                    Submitting...
                  </>
                ) : (
                  reallocationPlan
                    ? "Review relocation"
                    : "Confirm Booking"
                )}
              </button>
            </div>
          </div>
        </form>
      </div>
      {isSuperAdmin && reallocationPlan && reallocationDialogOpen && (
        <SpecialEventReallocationPicker
          plan={reallocationPlan}
          selections={reallocationChoices}
          resources={availableFacilities}
          overrideReason={specialEventOverrideReason}
          relocationMonth={relocationMonth}
          onMonthChange={refreshReallocationCandidates}
          onSelect={(bookingId, candidate) =>
            setReallocationChoices((current) => ({
              ...current,
              [bookingId]: candidate,
            }))
          }
          onConfirm={() => handleSubmit(null, true)}
          onBack={() => {
            setReallocationDialogOpen(false);
            if (!reallocationPlan.affected_special_events?.length && reallocationNotice) {
              setReallocationPlan(null);
              setReallocationNotice("");
            }
          }}
          notice={reallocationNotice}
          submitting={submitting || refreshingReallocation}
        />
      )}
    </div>
  );
}
