export const DEFAULT_BOOKINGS_TAB = "all";

const DISPLACEMENT_DECISIONS = new Set([
  "displaced_by_higher_tier_booking",
  "displaced_by_priority_booking",
]);

function localDateKey(date) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
}

function bookingDateKey(value) {
  const date = String(value ?? "").slice(0, 10);
  return /^\d{4}-\d{2}-\d{2}$/.test(date) ? date : "";
}

function isConfirmedBooking(booking) {
  return ["confirmed", "approved"].includes(
    String(booking?.status ?? "").toLowerCase(),
  );
}

export function isDisplacedBooking(booking) {
  return (
    String(booking?.status ?? "").toLowerCase() === "pending" &&
    DISPLACEMENT_DECISIONS.has(
      String(booking?.priority_decision ?? "").toLowerCase(),
    )
  );
}

export function formatDisplacementDate(value) {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return String(value).slice(0, 10);
  }

  return date.toLocaleDateString(undefined, {
    month: "short",
    day: "numeric",
    year: "numeric",
  });
}

export function getBookingWorkflowStats(bookings, today = new Date()) {
  const todayKey = localDateKey(today);
  const currentBookings = Array.isArray(bookings) ? bookings : [];
  const confirmedBookings = currentBookings.filter(isConfirmedBooking);

  return {
    today: confirmedBookings.filter((booking) => {
      const startDate = bookingDateKey(booking.start_date || booking.date);
      const endDate = bookingDateKey(booking.end_date || booking.date || startDate);
      return startDate && endDate && startDate <= todayKey && endDate >= todayKey;
    }).length,
    upcoming: confirmedBookings.filter((booking) => {
      const startDate = bookingDateKey(booking.start_date || booking.date);
      return startDate && startDate > todayKey;
    }).length,
  };
}

export function getBookingEmptyMessage(tab) {
  switch (tab) {
    case "facility":
      return "No facility bookings to show.";
    case "vehicle":
      return "No vehicle bookings to show.";
    default:
      return "No bookings to show.";
  }
}
