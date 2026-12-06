export function getBookingResourceNames(booking = {}) {
  const names = Array.isArray(booking.resource_names) && booking.resource_names.length
    ? booking.resource_names
    : Array.isArray(booking.facilities) && booking.facilities.length
      ? booking.facilities.map((facility) => facility.name || facility.resource_name)
      : Array.isArray(booking.vehicles)
        ? booking.vehicles.map((vehicle) => vehicle.name || vehicle.resource_name)
        : [];
  const validNames = names.filter(Boolean);
  if (validNames.length) return validNames;

  const primaryName =
    typeof booking.resource === "object"
      ? booking.resource?.name || booking.resource?.resource_name
      : booking.resource;
  return [
    primaryName || booking.resource_name || booking.item_name || "Unknown Resource",
  ];
}

export function getBookingResourceType(booking = {}) {
  const resourceType = String(
    booking.resource_type ||
      booking.item_type ||
      booking.resource?.resource_type ||
      booking.resource?.type ||
      "",
  ).toLowerCase();

  if (resourceType.includes("vehicle")) return "vehicle";
  if (resourceType.includes("facility")) return "facility";
  if (Array.isArray(booking.vehicles) && booking.vehicles.length > 0) {
    return "vehicle";
  }
  if (Array.isArray(booking.facilities) && booking.facilities.length > 0) {
    return "facility";
  }

  return "";
}

export function getBookingResourceIds(booking = {}) {
  const ids = [
    ...(Array.isArray(booking.resource_ids) ? booking.resource_ids : []),
    ...(Array.isArray(booking.facilities)
      ? booking.facilities.map((facility) => facility.resource_id ?? facility.id)
      : []),
    ...(Array.isArray(booking.vehicles)
      ? booking.vehicles.map((vehicle) => vehicle.resource_id ?? vehicle.id)
      : []),
    booking.resource_id ?? booking.item_id ?? booking.resourceId,
    typeof booking.resource === "object"
      ? booking.resource?.resource_id ?? booking.resource?.id
      : null,
  ];
  return [...new Set(ids.filter((id) => id != null).map(String))];
}
