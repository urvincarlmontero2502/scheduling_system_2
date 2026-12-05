export function formatResourcePrice(value) {
  if (value == null || String(value).trim() === "") return "₱--";

  const amount = Number(value);
  if (!Number.isFinite(amount) || amount < 0) return "₱--";

  return new Intl.NumberFormat("en-PH", {
    style: "currency",
    currency: "PHP",
    minimumFractionDigits: 2,
  }).format(amount);
}

export function calculateHourlyRentalEstimate(startMinute, endMinute, rate) {
  if (
    !Number.isFinite(startMinute) ||
    !Number.isFinite(endMinute) ||
    endMinute <= startMinute
  ) {
    return null;
  }

  const durationMinutes = endMinute - startMinute;
  const billableHours = Math.ceil(durationMinutes / 60);
  const hourlyRate = Number(rate);
  const hasHourlyRate =
    rate != null &&
    String(rate).trim() !== "" &&
    Number.isFinite(hourlyRate) &&
    hourlyRate >= 0;

  return {
    durationMinutes,
    billableHours,
    total: hasHourlyRate ? hourlyRate * billableHours : null,
  };
}

export function dateTimeToMinutes(date, time, isEnd = false) {
  const datePart = String(date || "").split("T")[0];
  const dayStart = Date.parse(`${datePart}T00:00:00Z`);
  if (!Number.isFinite(dayStart)) return null;

  const match = String(time || "").match(/(\d{1,2}):(\d{2})\s*(AM|PM)?/i);
  let minuteOfDay = isEnd ? 24 * 60 : 0;
  if (match) {
    let hours = Number(match[1]);
    const period = (match[3] || "").toUpperCase();
    if (period === "PM" && hours < 12) hours += 12;
    if (period === "AM" && hours === 12) hours = 0;
    minuteOfDay = hours * 60 + Number(match[2]);
  }

  return dayStart / 60000 + minuteOfDay;
}

export function calculateBookingHourlyEstimate(booking) {
  return calculateHourlyRentalEstimate(
    dateTimeToMinutes(booking?.start_date, booking?.start_time),
    dateTimeToMinutes(
      booking?.end_date || booking?.start_date,
      booking?.end_time,
      true,
    ),
    booking?.price_per_hour,
  );
}

export function calculateVehicleBookingEstimate(booking, vehicle) {
  const rate =
    vehicle?.price_per_hour ??
    vehicle?.pivot?.price_per_hour ??
    (String(vehicle?.resource_id) === String(booking?.resource_id)
      ? booking?.price_per_hour
      : null);
  const durationMinutes =
    vehicle?.duration_minutes ?? vehicle?.pivot?.duration_minutes;

  if (Number.isFinite(Number(durationMinutes)) && Number(durationMinutes) > 0) {
    return calculateHourlyRentalEstimate(0, Number(durationMinutes), rate);
  }

  return calculateHourlyRentalEstimate(
    dateTimeToMinutes(booking?.start_date, booking?.start_time),
    dateTimeToMinutes(
      booking?.end_date || booking?.start_date,
      booking?.end_time,
      true,
    ),
    rate,
  );
}

export function calculateDailyBookingEstimate(startDate, endDate, rate) {
  const start = Date.parse(`${String(startDate || "").split("T")[0]}T00:00:00Z`);
  const end = Date.parse(`${String(endDate || "").split("T")[0]}T00:00:00Z`);
  if (!Number.isFinite(start) || !Number.isFinite(end) || end < start) return null;

  const billableDays = Math.floor((end - start) / 86400000) + 1;
  const hasDailyRate =
    rate != null &&
    String(rate).trim() !== "" &&
    Number.isFinite(Number(rate)) &&
    Number(rate) >= 0;

  return {
    billableDays,
    dailyRate: hasDailyRate ? Number(rate) : null,
    total: hasDailyRate ? Number(rate) * billableDays : null,
  };
}

export function calculateFacilityBookingEstimate(booking, resources = []) {
  const resourceNames = Array.isArray(booking?.resource_names)
    ? booking.resource_names
    : [];
  const facilities =
    Array.isArray(booking?.facilities) && booking.facilities.length
      ? booking.facilities
      : [
          {
            resource_id: booking?.resource_id,
            name:
              booking?.resource_name ||
              booking?.resource?.name ||
              (typeof booking?.resource === "string" ? booking.resource : ""),
            price_per_day: booking?.price_per_day,
          },
        ];
  const dateRange = String(booking?.date || "").split(/\s+to\s+/i);
  const startDate = booking?.start_date || dateRange[0];
  const endDate = booking?.end_date || dateRange[1] || startDate;
  const estimates = facilities.map((facility, index) => {
    const resourceId =
      facility.resource_id ?? facility.id ?? facility.pivot?.resource_id;
    const resource = resources.find(
      (item) =>
        (resourceId != null &&
          String(item.resource_id ?? item.id) === String(resourceId)) ||
        (facility.name &&
          String(item.name || item.resource_name || "").toLowerCase() ===
            String(facility.name).toLowerCase()),
    );
    const rate =
      facility.pivot?.price_per_day ??
      facility.price_per_day ??
      (resourceId != null &&
        String(resourceId) === String(booking?.resource_id)
        ? booking?.price_per_day
        : null) ??
      resource?.price_per_day;

    return {
      name:
        facility.name ||
        facility.resource_name ||
        resourceNames[index] ||
        resource?.name ||
        resource?.resource_name ||
        `Facility ${index + 1}`,
      rate,
      estimate: calculateDailyBookingEstimate(startDate, endDate, rate),
    };
  });
  const firstEstimate = estimates[0]?.estimate;
  if (!firstEstimate) return null;

  const allRatesConfigured = estimates.every(({ estimate }) =>
    Number.isFinite(estimate?.dailyRate),
  );
  const allTotalsConfigured = estimates.every(({ estimate }) =>
    Number.isFinite(estimate?.total),
  );

  return {
    billableDays: firstEstimate.billableDays,
    dailyRate: allRatesConfigured
      ? estimates.reduce((total, { estimate }) => total + estimate.dailyRate, 0)
      : null,
    total: allTotalsConfigured
      ? estimates.reduce((total, { estimate }) => total + estimate.total, 0)
      : null,
    resourceEstimates: estimates.map(({ name, estimate }) => ({
      name,
      dailyRate: estimate?.dailyRate ?? null,
      total: estimate?.total ?? null,
    })),
  };
}

export function formatRentalDuration(durationMinutes) {
  return `${Math.floor(durationMinutes / 60)}h${
    durationMinutes % 60 ? ` ${durationMinutes % 60}m` : ""
  }`;
}

export function parseResourceInclusions(value) {
  if (typeof value !== "string" || !value.trim()) return [];

  return value
    .split(/[\r\n,]+/)
    .map((item) => item.trim())
    .filter(Boolean);
}
