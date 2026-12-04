import client from "./client";
import {
  readCache,
  writeCache,
  CACHE_KEYS,
  invalidateCache,
} from "../utils/cache";

// Cache TTL: 2 minutes for most data
const CACHE_TTL = 1000 * 60 * 2;

// --- Auth -------------------------------------------------------------
export const login = (credentials) => client.post("/login", credentials);
export const forgotPassword = (email) =>
  client.post("/forgot-password", { email });
export const resetPassword = (payload) => client.post("/reset-password", payload);
export const getGoogleRedirect = () => client.get("/auth/google");
export const googleCallback = (code, state) =>
  client.post("/auth/google/callback", { code, state });
export const completeGoogleRegistration = (barangay, credentials) =>
  client.post("/auth/google/complete-registration", {
    barangay,
    ...credentials,
  });
export const registerStaff = (payload) =>
  client.post("/registration-requests", payload);
export const requestRegistrationStatusVerification = (email) =>
  client.post("/registration-lookup", { email });
export const verifyRegistrationStatus = (email, token) =>
  client.post("/registration-lookup/verify", { email, token });
export const verifyRegistrationStatusByCellNumber = (cell_number, password) =>
  client.post("/registration-lookup/cell-number", { cell_number, password });

// --- System Settings (admin only) ------------------------------------
export const fetchBookingReminderSettings = () =>
  client.get("/admin/settings/booking-reminder");
export const updateBookingReminderSettings = (daysBefore, smsEnabled) =>
  client.put("/admin/settings/booking-reminder", {
    days_before: daysBefore,
    sms_enabled: smsEnabled,
  });
export const fetchBookingDecisionWindow = () =>
  client.get("/admin/settings/booking-decision-window");
export const updateBookingDecisionWindow = (seconds) =>
  client.put("/admin/settings/booking-decision-window", { seconds });
export const fetchActivityLogs = (params = {}) =>
  client.get("/admin/activity-logs", { params });
export const fetchBookingRemovalRequest = (bookingId) =>
  client.get(`/bookings/${bookingId}/removal-request`);
export const requestBookingRemoval = (bookingId) =>
  client.post(`/bookings/${bookingId}/removal-request`);
export const fetchBookingRemovalRequests = () =>
  client.get("/booking-removal-requests");
export const rejectBookingRemovalRequest = (id) =>
  client.post(`/booking-removal-requests/${id}/reject`);
export const fetchAdminPriorityCategories = () =>
  client.get("/admin/priority-categories");
export const updatePriorityCategories = (categories) =>
  client.put("/admin/priority-categories", { categories });
export const updatePriorityCategory = (id, tier) =>
  client.put(`/admin/priority-categories/${id}`, { tier });

// --- Registration Requests (admin approval workflow) ------------------------
export const fetchRegistrationRequests = () =>
  client.get("/registration-requests");
export const fetchProcessedRegistrationRequests = () =>
  client.get("/registration-requests/processed");
export const fetchRegistrationRequest = (id) =>
  client.get(`/registration-requests/${id}`);
export const approveRegistration = (id) => {
  invalidateCache(CACHE_KEYS.REGISTRATIONS_PENDING);
  invalidateCache(CACHE_KEYS.REGISTRATIONS_PROCESSED);
  return client.post(`/registration-requests/${id}/approve`);
};
export const rejectRegistration = (id, notes) => {
  invalidateCache(CACHE_KEYS.REGISTRATIONS_PENDING);
  invalidateCache(CACHE_KEYS.REGISTRATIONS_PROCESSED);
  return client.post(`/registration-requests/${id}/reject`, { notes });
};

// --- Auth -------------------------------------------------------------
export const logout = () => client.post("/logout");
export const fetchCurrentUser = () => client.get("/user");
export const updateUser = (payload) => client.put("/user", payload);
export const updateProfileImage = (formData) =>
  client.post("/user/profile-image", formData);
export const changeEmail = (payload) => client.put("/user/email", payload);
export const verifyEmailChange = (token) =>
  client.post("/verify-email-change", { token });
export const updatePassword = (payload) =>
  client.put("/user/password", payload);
export const fetchUsers = () => client.get("/users");
export const promoteUser = (userId, payload) =>
  client.put(`/users/${userId}/role`, payload);
export const deleteUser = (userId) => client.delete(`/users/${userId}`);
export const fetchTrashedUsers = () => client.get("/users/trashed");
export const restoreUser = (userId) =>
  client.post(`/users/${userId}/restore`);
export const forceDeleteUser = (userId) =>
  client.delete(`/users/${userId}/force`);
export const fetchSpecialEventTemplates = () => client.get("/special-events");
const invalidateSpecialEventCaches = () => {
  invalidateCache(CACHE_KEYS.BOOKINGS, false);
  invalidateCache(CACHE_KEYS.CALENDAR_BOOKINGS, false);
  invalidateCache(CACHE_KEYS.SPECIAL_EVENTS, false);
  window.dispatchEvent(new Event("cacheInvalidated"));
};
export const fetchSpecialEventMoveSources = () =>
  client.get("/admin/special-events/move/sources");
export const previewSpecialEventMove = (payload) =>
  client.post("/admin/special-events/move/preview", payload);
export const previewPriorityEvent = (payload) =>
  client.post("/admin/priority-events/preview", payload);
export const fetchPriorityEventHistory = () =>
  client.get("/admin/priority-events");
export const applyPriorityEvent = async (payload) => {
  const response = await client.post("/admin/priority-events", payload);
  invalidateSpecialEventCaches();
  return response;
};
export const undoPriorityEvent = async (batchId, restoreAvailableOnly = false) => {
  const response = await client.post(
    `/admin/priority-events/${batchId}/undo`,
    restoreAvailableOnly ? { restore_available_only: true } : {},
  );
  invalidateSpecialEventCaches();
  return response;
};
export const applySpecialEventMove = async (payload) => {
  const response = await client.post("/admin/special-events/move", payload);
  invalidateSpecialEventCaches();
  return response;
};
export const createSpecialEventTemplate = async (payload) => {
  const response = await client.post("/special-events", payload);
  invalidateSpecialEventCaches();
  return response;
};
export const updateSpecialEventTemplate = async (id, payload) => {
  const response = await client.put(`/special-events/${id}`, payload);
  invalidateSpecialEventCaches();
  return response;
};
export const deleteSpecialEventTemplate = async (id) => {
  const response = await client.delete(`/special-events/${id}`);
  invalidateSpecialEventCaches();
  return response;
};

// --- Assets / Media ---------------------------------------------------
export const uploadAsset = (file, assetType) => {
  const formData = new FormData();
  formData.append("file", file);
  formData.append("asset_type", assetType);
  return client.post("/uploads", formData);
};

export const deleteAsset = (path, assetType) =>
  client.delete("/uploads", { data: { path, assetType: assetType } });

export const getAssetUrl = (path) => {
  if (!path) return null;
  // If already a full URL, return as-is
  if (path.startsWith("http://") || path.startsWith("https://")) {
    return path;
  }
  // Resolve relative path against backend storage
  const baseUrl =
    import.meta.env.VITE_API_URL || "http://scheduler-backend.test";
  return `${baseUrl}/storage/uploads/${path}`;
};

// FALLBACK: Generate avatar URL from initials using ui-avatars.com
export const getAvatarFallback = (name, email, size = 64) => {
  const initials = (name || email || "U")
    .split(" ")
    .map((w) => w[0])
    .join("")
    .toUpperCase()
    .substring(0, 2);
  const colors = ["blue", "green", "purple", "red", "orange"];
  // Simple hash for deterministic color selection
  let hash = 0;
  for (let i = 0; i < (initials + email).length; i++) {
    hash = (hash * 31 + (initials + email).charCodeAt(i)) | 0;
  }
  const color = colors[Math.abs(hash) % colors.length];
  return `https://ui-avatars.com/api/?name=${encodeURIComponent(initials)}&background=${color}&size=${size}&font-bold=true`;
};

// Helper: try to load an image URL, fall back to generated avatar on error
export const resolveImageUrl = (imagePath, fullName, email, size = 64) => {
  if (!imagePath) {
    return getAvatarFallback(fullName, email, size);
  }
  if (imagePath.startsWith("http://") || imagePath.startsWith("https://")) {
    return imagePath;
  }
  return getAssetUrl(imagePath) || getAvatarFallback(fullName, email, size);
};

// --- Bookings -----------------------------------------------------------
export const fetchDashboardStats = () => client.get("/dashboard/stats");
export const fetchPriorityCategories = (resourceType) =>
  client.get("/priority-categories", {
    params: resourceType ? { resource_type: resourceType } : undefined,
  });

export const fetchBookings = (params) => {
  if (!params) {
    const cached = readCache(CACHE_KEYS.BOOKINGS, CACHE_TTL);
    if (cached) {
      if (cached.length === 0) {
        invalidateCache(CACHE_KEYS.BOOKINGS);
      } else {
        return Promise.resolve({ data: cached });
      }
    }
  }
  return client.get("/bookings", { params }).then((res) => {
    if (!params) {
      const d = res?.data;
      const data = Array.isArray(d) ? d : Array.isArray(d?.data) ? d.data : [];
      if (data.length > 0) {
        writeCache(CACHE_KEYS.BOOKINGS, data);
      }
      return { data };
    }
    return res;
  });
};
export const fetchCalendarBookings = () => client.get("/bookings/calendar");
export const previewSpecialEventReallocation = (payload) =>
  client.post("/bookings/special-event-reallocation-preview", payload);
export const fetchResourceReport = (params) =>
  client.get("/reports", { params });
export const fetchRemovedBookings = () => client.get("/bookings/removed");
export const restoreBooking = (id) => {
  invalidateCache(CACHE_KEYS.BOOKINGS);
  return client.post(`/bookings/${id}/restore`);
};
export const forceDeleteBooking = (id) => {
  invalidateCache(CACHE_KEYS.BOOKINGS);
  return client.delete(`/bookings/${id}/force`);
};
export const createBooking = async (payload) => {
  const response = await client.post("/bookings", payload);
  invalidateCache(CACHE_KEYS.BOOKINGS);
  return response;
};
export const checkAvailability = (params) =>
  client.get("/bookings/availability", { params });
export const updateBookingStatus = (id, status, extra = {}) =>
  client.patch(`/bookings/${id}/status`, { status, ...extra });
export const fetchBookingStatus = (id) => client.get(`/bookings/${id}/status`);

// Invalidate booking cache after mutation
export const invalidateBookingsCache = () =>
  invalidateCache(CACHE_KEYS.BOOKINGS);

// Delete a booking
export const deleteBooking = (id) => {
  invalidateCache(CACHE_KEYS.BOOKINGS);
  return client.delete(`/bookings/${id}`);
};
export const approveBookingRemovalRequest = (id) => {
  invalidateCache(CACHE_KEYS.BOOKINGS);
  return client.post(`/booking-removal-requests/${id}/approve`);
};

// --- Resources (facilities & vehicles) ---------------------------------
const extractArray = (res) => {
  const d = res?.data;
  if (Array.isArray(d)) return d;
  if (Array.isArray(d?.data)) return d.data;
  return [];
};

export const fetchResources = (type) => {
  const cacheKey = type
    ? `${CACHE_KEYS.RESOURCES}_${type}`
    : CACHE_KEYS.RESOURCES;
  const cached = readCache(cacheKey, CACHE_TTL);
  if (cached) {
    // Don't serve empty arrays from cache — force a fresh fetch
    if (cached.length === 0) {
      invalidateCache(cacheKey);
    } else {
      return Promise.resolve({ data: cached });
    }
  }
  return client.get("/resources", { params: { type } }).then((res) => {
    const data = extractArray(res);
    // Only cache non-empty results to avoid stale empty-array lock-in
    if (data.length > 0) {
      writeCache(cacheKey, data);
    }
    return { data };
  });
};

export const fetchTrashedResources = () => client.get("/resources/trashed");

export const restoreResource = (id) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.post(`/resources/${id}/restore`);
};

export const forceDeleteResource = (id) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.delete(`/resources/${id}/force`);
};

export const createResource = (payload) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.post("/resources", payload);
};

export const updateResource = (id, payload) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.put(`/resources/${id}`, payload);
};

export const createResourceBlockedPeriod = (resourceId, payload) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.post(`/resources/${resourceId}/blocked-periods`, payload);
};

export const deleteResourceBlockedPeriod = (resourceId, periodId) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.delete(`/resources/${resourceId}/blocked-periods/${periodId}`);
};

export const deleteResource = (id) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.delete(`/resources/${id}`);
};

// Maintenance status toggle
export const setResourceMaintenance = (id) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.patch(`/resources/${id}/maintenance/on`);
};

export const setResourceAvailable = (id) => {
  invalidateCache(CACHE_KEYS.RESOURCES);
  return client.patch(`/resources/${id}/maintenance/off`);
};

export const checkHealth = () => client.get("/health");
export const getBarangays = () => client.get("/barangays");
export const deleteAccount = () =>
  client.put("/user", { delete_account: true });
