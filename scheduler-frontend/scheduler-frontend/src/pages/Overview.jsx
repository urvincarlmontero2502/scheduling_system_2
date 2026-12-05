import { useState, useEffect, useRef } from "react";
import { useNavigate } from "react-router-dom";
import { formatResourcePrice } from "../utils/resourcePricing";
import { useAuth } from "../context/AuthContext";
import { useCachedData } from "../hooks/useCachedData";
import { useTabUrlSync } from "../hooks/useTabUrlSync";
import { CACHE_KEYS } from "../utils/cache";
import {
  Search,
  Building2,
  Car,
  Image as ImageIcon,
  Users as UserGroupIcon,
  Clock,
  CheckCircle,
  Building,
  Truck,
  Plus,
  Filter,
  ChevronDown,
  Check,
} from "lucide-react";
import * as api from "../api/endpoints";
import FacilityBookingModal from "../components/FacilityBookingModal";
import VehicleBookingModal from "../components/VehicleBookingModal";
import SpecialEventOverrideResult from "../components/SpecialEventOverrideResult";

async function fetchGlobalBookingStats() {
  const response = await api.fetchDashboardStats();
  return { data: [response.data] };
}

/** Format capacity with "pax" suffix, avoiding duplication */
function formatCapacity(cap) {
  if (!cap) return "Not specified";
  if (/\bpax$/i.test(cap)) return cap;
  return `${cap} pax`;
}

const VEHICLE_FILTER_OPTIONS = [
  {
    value: "all",
    label: "All vehicle types",
    detail: "Show every vehicle",
    icon: Filter,
  },
  {
    value: "heavy",
    label: "Heavy machines",
    detail: "Construction and lifting equipment",
    icon: Truck,
  },
  {
    value: "service",
    label: "Service vehicles",
    detail: "Passenger and municipal vehicles",
    icon: Car,
  },
];

export default function Overview() {
  const { user } = useAuth();
  const isSuperAdmin = user?.role === "admin";
  const bookingActionLabel = ["admin", "barangay_admin", "staff"].includes(
    user?.role,
  )
    ? "Book"
    : "Request Booking";
  const navigate = useNavigate();

  // Cached data hooks — data persists across page switches
  const {
    data: resources,
    loading,
    refetch: refetchResources,
  } = useCachedData("resources", api.fetchResources);
  const {
    data: statsRecords,
    loading: statsLoading,
    refetch: refetchStats,
  } = useCachedData(
    CACHE_KEYS.BOOKING_STATS,
    fetchGlobalBookingStats,
  );
  const stats = statsRecords[0] || {};

  const [selectedResource, setSelectedResource] = useState(null);
  const [facilityVehicle, setFacilityVehicle] = useState(null);
  const [facilityVehiclePrefill, setFacilityVehiclePrefill] = useState(null);
  const [specialEventOverrideResult, setSpecialEventOverrideResult] =
    useState(null);
  // URL-synchronized sub-tab state
  const [mainFilter, setMainFilter] = useTabUrlSync("tab", "all");
  const [vehicleSubFilter, setVehicleSubFilter] = useState("all");
  const [isVehicleFilterOpen, setIsVehicleFilterOpen] = useState(false);
  const [searchQuery, setSearchQuery] = useState("");
  const vehicleFilterRef = useRef(null);
  const vehicleFilterButtonRef = useRef(null);
  const vehicleFilterOptionRefs = useRef([]);

  const selectedVehicleFilter = VEHICLE_FILTER_OPTIONS.find(
    (option) => option.value === vehicleSubFilter,
  );

  useEffect(() => {
    if (!isVehicleFilterOpen) return undefined;

    const closeOnOutsideClick = (event) => {
      if (!vehicleFilterRef.current?.contains(event.target)) {
        setIsVehicleFilterOpen(false);
      }
    };
    const closeOnEscape = (event) => {
      if (event.key === "Escape") {
        setIsVehicleFilterOpen(false);
        vehicleFilterButtonRef.current?.focus();
      }
    };

    document.addEventListener("pointerdown", closeOnOutsideClick);
    document.addEventListener("keydown", closeOnEscape);
    return () => {
      document.removeEventListener("pointerdown", closeOnOutsideClick);
      document.removeEventListener("keydown", closeOnEscape);
    };
  }, [isVehicleFilterOpen]);

  useEffect(() => {
    if (!isVehicleFilterOpen) return undefined;

    const selectedIndex = VEHICLE_FILTER_OPTIONS.findIndex(
      (option) => option.value === vehicleSubFilter,
    );
    const focusFrame = window.requestAnimationFrame(() => {
      vehicleFilterOptionRefs.current[selectedIndex]?.focus();
    });
    return () => window.cancelAnimationFrame(focusFrame);
  }, [isVehicleFilterOpen, vehicleSubFilter]);

  useEffect(() => {
    const refreshVisibleDashboard = () => {
      if (document.visibilityState === "visible") {
        refetchStats();
      }
    };
    const intervalId = window.setInterval(refreshVisibleDashboard, 30_000);
    window.addEventListener("focus", refreshVisibleDashboard);
    document.addEventListener("visibilitychange", refreshVisibleDashboard);

    return () => {
      window.clearInterval(intervalId);
      window.removeEventListener("focus", refreshVisibleDashboard);
      document.removeEventListener("visibilitychange", refreshVisibleDashboard);
    };
  }, [refetchStats]);

  const handleOpenBooking = (resource) => {
    setFacilityVehicle(null);
    setFacilityVehiclePrefill(null);
    setSelectedResource(resource);
  };

  const handleAddVehicleToFacility = (vehicle, formValues) => {
    setFacilityVehicle(vehicle);
    setFacilityVehiclePrefill(formValues);
  };

  const handleCloseFacilityBooking = () => {
    setSelectedResource(null);
    setFacilityVehicle(null);
    setFacilityVehiclePrefill(null);
  };

  const handleCloseVehicleBooking = () => {
    if (resourceType === "facility" && facilityVehicle) {
      setFacilityVehicle(null);
      setFacilityVehiclePrefill(null);
      return;
    }

    setSelectedResource(null);
  };

  const handleSelectVehicle = (vehicle) => {
    if (facilityVehicle) {
      setFacilityVehicle(vehicle);
      return;
    }

    setSelectedResource(vehicle);
  };

  const handleVehicleFilterOptionKeyDown = (event, index) => {
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      const direction = event.key === "ArrowDown" ? 1 : -1;
      const nextIndex =
        (index + direction + VEHICLE_FILTER_OPTIONS.length) %
        VEHICLE_FILTER_OPTIONS.length;
      vehicleFilterOptionRefs.current[nextIndex]?.focus();
    } else if (event.key === "Home" || event.key === "End") {
      event.preventDefault();
      const indexToFocus =
        event.key === "Home" ? 0 : VEHICLE_FILTER_OPTIONS.length - 1;
      vehicleFilterOptionRefs.current[indexToFocus]?.focus();
    } else if (event.key === "Enter" || event.key === " ") {
      event.preventDefault();
      setVehicleSubFilter(VEHICLE_FILTER_OPTIONS[index].value);
      setIsVehicleFilterOpen(false);
      vehicleFilterButtonRef.current?.focus();
    }
  };

  const handleBookingSubmit = (payload) => {
    return api
      .createBooking(payload)
      .then((response) => {
        window.dispatchEvent(new Event("bookingUpdated"));
        return response;
      })
      .catch((err) => {
        const status = err?.response?.status;
        if (status === 409) {
          const data = err?.response?.data || {};
          if (data.needs_reallocation) {
            return Promise.reject({
              type: "needs_reallocation",
              message: data.message || "Choose a new place for the special event.",
              plan: data,
            });
          }
          const alternatives = data.alternatives || [];
          return Promise.reject({
            type: "conflict",
            message:
              data.message ||
              "The selected resource is unavailable during this time.",
            alternatives,
            suggestions: data.suggestions || [],
            recommendations: data.recommendations || [],
            pendingConflicts: data.pending_conflicts || [],
          });
        }
        return Promise.reject({
          type: "error",
          message:
            err?.response?.data?.message || "Failed to submit booking request.",
        });
      });
  };

  const allFacilities = resources.filter(
    (r) => r?.type?.toLowerCase() === "facility",
  );
  const allVehicles = resources.filter(
    (r) => r?.type?.toLowerCase() === "vehicle",
  );

  // Apply search + status filter
  const applyFilters = (items) => {
    return items.filter((item) => {
      // Search filter
      if (searchQuery) {
        const query = searchQuery.toLowerCase();
        const name = (item?.name || "").toLowerCase();
        const description = (item?.description || "").toLowerCase();
        if (!name.includes(query) && !description.includes(query)) return false;
      }
      return true;
    });
  };

  const facilities = applyFilters(allFacilities).sort((a, b) =>
    (a?.name || "").localeCompare(b?.name || ""),
  );
  const vehicles = applyFilters(allVehicles).sort((a, b) =>
    (a?.name || "").localeCompare(b?.name || ""),
  );

  // Helper function to categorize vehicles based on their names (with typo handling for 'abulance')
  const getVehicleCategory = (name = "") => {
    const lower = name.toLowerCase();
    if (
      lower.includes("dumptruck") ||
      lower.includes("truck mounted crane") ||
      lower.includes("backhoe") ||
      lower.includes("payloader") ||
      lower.includes("bulldozer") ||
      lower.includes("road roller") ||
      lower.includes("grader") ||
      lower.includes("self load") ||
      lower.includes("cargo truck") ||
      lower.includes("man lift")
    ) {
      return "heavy";
    }
    if (lower.includes("ambul") || lower.includes("abul")) {
      return "ambulance";
    }
    return "service";
  };

  const heavyEquipment = vehicles.filter(
    (v) => getVehicleCategory(v.name) === "heavy",
  );
  const ambulances = vehicles.filter(
    (v) => getVehicleCategory(v.name) === "ambulance",
  );
  const serviceVehicles = vehicles.filter(
    (v) => getVehicleCategory(v.name) === "service",
  );

  // Filtered vehicles based on sub-category selection
  const filteredVehicles = vehicles.filter((v) => {
    if (vehicleSubFilter === "all") return true;
    return getVehicleCategory(v.name) === vehicleSubFilter;
  });

  // Available resources (for stats display)
  const availableFacilities = allFacilities.filter(
    (f) => f?.available === true || f?.status === "available",
  );
  const availableVehicles = allVehicles.filter(
    (v) => v?.available === true || v?.status === "available",
  );

  const STATS_ITEMS = [
    {
      label: "Pending requests",
      value: statsLoading ? "..." : (stats.pending ?? 0),
      icon: Clock,
      color: "text-orange-500",
      labelColor: "text-orange-600",
    },
    {
      label: "Confirmed bookings",
      value: statsLoading ? "..." : (stats.confirmed ?? 0),
      icon: CheckCircle,
      color: "text-green-600",
      labelColor: "text-green-700",
    },
    {
      label: "Facilities",
      value: loading
        ? "..."
        : `${availableFacilities.length}/${allFacilities.length}`,
      subLabel: "(available/total)",
      icon: Building,
    },
    {
      label: "Vehicles",
      value: loading
        ? "..."
        : `${availableVehicles.length}/${allVehicles.length}`,
      subLabel: "(available/total)",
      icon: Truck,
    },
  ];

  const resourceType = selectedResource?.type?.toLowerCase();

  return (
    <div className="p-4 md:p-6 w-full max-w-full">
      {/* Stats Grid */}
      <div className="grid grid-cols-2 gap-4 mb-4 lg:grid-cols-4">
        {STATS_ITEMS.map((stat) => (
          <div
            key={stat.label}
            className={`relative p-2.5 rounded-xl border border-slate-200 bg-white shadow-xs ${loading ? "animate-pulse" : ""}`}>
            <div className="flex items-center justify-between">
              <p
                className={`font-mono text-3xl font-bold ${stat.color || "text-slate-900"}`}>
                {loading ? (
                  <span className="inline-block h-8 w-14 bg-slate-200 rounded-md"></span>
                ) : (
                  stat.value
                )}
              </p>
              {stat.icon && (
                <stat.icon
                  size={20}
                  className={`${stat.color || "text-slate-300"} opacity-70`}
                />
              )}
            </div>
            <p
              className={`mt-1 text-xs uppercase tracking-wider font-semibold ${stat.labelColor || "text-slate-500"}`}>
              {stat.label}
              {stat.subLabel ? ` ${stat.subLabel}` : ""}
            </p>
          </div>
        ))}
      </div>

      {/* Main Content Area */}
      <div className="space-y-4 pb-8 sm:pb-12">
        {/* Filter & Search Row */}
        <div className="flex flex-col lg:flex-row lg:items-start lg:justify-between gap-4 mb-4">
          {/* Left: Filter Tabs */}
          <div className="flex overflow-x-auto gap-2 pb-1 no-scrollbar whitespace-nowrap w-full lg:w-auto">
            <button
              onClick={() => {
                setMainFilter("all");
                setVehicleSubFilter("all");
              }}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                mainFilter === "all"
                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}>
              All Resources
            </button>
            <button
              onClick={() => {
                setMainFilter("facility");
              }}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                mainFilter === "facility"
                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}>
              Facilities Overview
            </button>
            <button
              onClick={() => {
                setMainFilter("vehicle");
              }}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                mainFilter === "vehicle"
                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}>
              Vehicles Overview
            </button>
            <button
              onClick={() => {
                setMainFilter("maintenance");
                setVehicleSubFilter("all");
              }}
              className={`flex items-center justify-center gap-2 px-4 py-2 text-[13px] font-semibold rounded-lg border transition-all shrink-0 ${
                mainFilter === "maintenance"
                  ? "bg-brand text-white shadow-sm border-brand"
                  : "bg-white border border-line text-steel hover:bg-paper transition-colors"
              }`}>
              In Maintenance
            </button>
          </div>

          {/*-Search Bar*/}
          <div className="flex w-full flex-col gap-2 sm:flex-row lg:w-auto">
            {mainFilter === "vehicle" && (
              <div
                className="relative w-full sm:w-48"
                ref={vehicleFilterRef}
                onBlur={(event) => {
                  if (!event.currentTarget.contains(event.relatedTarget)) {
                    setIsVehicleFilterOpen(false);
                  }
                }}
              >
                <button
                  ref={vehicleFilterButtonRef}
                  type="button"
                  aria-label={`Filter vehicles by category: ${selectedVehicleFilter?.label || "All vehicle types"}`}
                  aria-haspopup="listbox"
                  aria-expanded={isVehicleFilterOpen}
                  aria-controls="vehicle-category-options"
                  onClick={() =>
                    setIsVehicleFilterOpen((isOpen) => !isOpen)
                  }
                  onKeyDown={(event) => {
                    if (
                      event.key === "ArrowDown" ||
                      event.key === "ArrowUp"
                    ) {
                      event.preventDefault();
                      setIsVehicleFilterOpen(true);
                    }
                  }}
                  className={`flex h-10 w-full items-center gap-2 rounded-lg border bg-white px-3 text-left shadow-sm transition focus:outline-none focus:ring-2 focus:ring-blue-100 ${
                    isVehicleFilterOpen
                      ? "border-blue-500"
                      : "border-slate-200 hover:border-slate-300"
                  }`}
                >
                  <Filter
                    size={15}
                    aria-hidden="true"
                    className="shrink-0 text-blue-600"
                  />
                  <span className="min-w-0 flex-1 whitespace-nowrap text-[13px] font-medium text-slate-700">
                    {selectedVehicleFilter?.label || "All vehicle types"}
                  </span>
                  <ChevronDown
                    size={15}
                    aria-hidden="true"
                    className={`shrink-0 text-slate-400 transition-transform ${
                      isVehicleFilterOpen ? "rotate-180" : ""
                    }`}
                  />
                </button>
                {isVehicleFilterOpen && (
                  <div
                    id="vehicle-category-options"
                    role="listbox"
                    aria-label="Vehicle categories"
                    className="absolute left-0 top-full z-50 mt-2 w-64 max-w-[calc(100vw-2rem)] rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl shadow-slate-900/10 ring-1 ring-black/5"
                  >
                    {VEHICLE_FILTER_OPTIONS.map((option, index) => {
                      const OptionIcon = option.icon;
                      const isSelected = option.value === vehicleSubFilter;
                      return (
                        <button
                          key={option.value}
                          ref={(element) => {
                            vehicleFilterOptionRefs.current[index] = element;
                          }}
                          type="button"
                          role="option"
                          tabIndex={-1}
                          aria-selected={isSelected}
                          onClick={() => {
                            setVehicleSubFilter(option.value);
                            setIsVehicleFilterOpen(false);
                            vehicleFilterButtonRef.current?.focus();
                          }}
                          onKeyDown={(event) =>
                            handleVehicleFilterOptionKeyDown(event, index)
                          }
                          className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors ${
                            isSelected
                              ? "bg-blue-50 text-blue-800"
                              : "text-slate-700 hover:bg-slate-50"
                          }`}
                        >
                          <span
                            className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-lg ${
                              isSelected
                                ? "bg-white text-blue-700"
                                : "bg-slate-100 text-slate-500"
                            }`}
                          >
                            <OptionIcon size={16} aria-hidden="true" />
                          </span>
                          <span className="min-w-0 flex-1">
                            <span className="block whitespace-nowrap text-[13px] font-medium">
                              {option.label}
                            </span>
                            <span className="block whitespace-nowrap text-[10px] text-slate-500">
                              {option.detail}
                            </span>
                          </span>
                          {isSelected && (
                            <Check
                              size={15}
                              aria-hidden="true"
                              className="shrink-0 text-blue-700"
                            />
                          )}
                        </button>
                      );
                    })}
                  </div>
                )}
              </div>
            )}
            <div className="relative flex w-full items-center sm:w-64">
              <Search
                size={14}
                className="absolute left-3 top-[52%] -translate-y-1/2 text-slate-400 pointer-events-none w-4 h-4"
              />
              <input
                type="text"
                placeholder="Search resources..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                className="h-10 w-full rounded-lg border border-slate-200 bg-white py-2 pl-10 pr-3 text-sm outline-none transition focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
              />
            </div>
          </div>
        </div>

        {/* Facilities Section (Shown if mainFilter is 'all' or 'facility') */}
        {(mainFilter === "all" ||
          mainFilter === "facility" ||
          mainFilter === "maintenance") && (
          <div>
            <h2 className="text-sm font-semibold text-slate-700 flex items-center gap-2 mb-3">
              <Building2 size={18} className="text-blue-700" /> Facilities
              Overview
            </h2>
            {loading ? (
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 w-full animate-pulse">
                {Array.from({ length: 4 }).map((_, i) => (
                  <div
                    key={i}
                    className="bg-white rounded-xl border border-slate-200/80 p-0 overflow-hidden shadow-2xs">
                    <div className="w-full h-28 sm:h-32 bg-slate-200/70 relative">
                      <div className="w-14 h-4 rounded-full bg-slate-300/60 absolute top-2 right-2"></div>
                    </div>
                    <div className="p-3 sm:p-4 flex flex-col gap-2.5">
                      <div className="h-4 w-3/4 bg-slate-200 rounded-md"></div>
                      <div className="h-3 w-1/3 bg-slate-200/80 rounded-md"></div>
                      <div className="h-3 w-full bg-slate-200/60 rounded-md"></div>
                      <div className="h-3 w-4/5 bg-slate-200/60 rounded-md"></div>
                      <div className="h-8 w-full bg-slate-200 rounded-lg mt-3"></div>
                    </div>
                  </div>
                ))}
              </div>
            ) : facilities.filter(
                (f) =>
                  mainFilter !== "maintenance" ||
                  f.is_maintenance ||
                  f.status === "maintenance",
              ).length === 0 ? (
              <div className="rounded-lg border border-dashed border-slate-200/80 bg-white p-4 text-center text-[12px] text-slate-500">
                {searchQuery
                  ? "No facilities match your current search. Try adjusting your search."
                  : "No facilities found."}
              </div>
            ) : (
              <div className="grid grid-cols-2 gap-4 w-full max-w-full sm:grid-cols-2 lg:grid-cols-4">
                {facilities
                  .filter(
                    (f) =>
                      mainFilter !== "maintenance" ||
                      f.is_maintenance ||
                      f.status === "maintenance",
                  )
                  .map((item) => {
                    const isMaintenance =
                      item.is_maintenance || item.status === "maintenance";
                    const rawCap = (item.capacity || "").trim();
                    const isValidCap =
                      rawCap &&
                      rawCap !== "pax" &&
                      rawCap !== "-" &&
                      rawCap !== "N/A";

                    return (
                      <div
                        key={item.resource_id || item.id}
                        onClick={() =>
                          !isMaintenance && handleOpenBooking(item)
                        }
                        className={`flex flex-col h-full rounded-xl bg-white border border-slate-200/80 overflow-hidden transition transform hover:shadow-md hover:-translate-y-0.5 ${isMaintenance ? "opacity-60 cursor-not-allowed" : ""}`}>
                        <div className="relative w-full h-24 sm:h-32 bg-gradient-to-br from-slate-100 to-slate-200 flex items-center justify-center shrink-0 overflow-hidden rounded-t-lg relative">
                          <span
                            className={`absolute top-2 right-2 z-10 px-2.5 py-0.5 text-[11px] font-medium rounded-full ${
                              item.available
                                ? "bg-blue-50 text-blue-700 border border-blue-200/60"
                                : item.is_maintenance ||
                                    item.status === "maintenance"
                                  ? "bg-yellow-50 text-yellow-800 border border-yellow-200/60"
                                  : "bg-slate-100 text-slate-600 border border-slate-300/60"
                            }`}>
                            {item.available
                              ? "Available"
                              : item.is_maintenance ||
                                  item.status === "maintenance"
                                ? "Maintenance"
                                : "Unavailable"}
                          </span>
                          <span className="absolute top-2 left-2 z-10 rounded-full border border-blue-100 bg-white/95 px-2 py-1 text-[10px] font-semibold text-blue-800 shadow-sm">
                            {formatResourcePrice(item.price_per_day)} / day
                          </span>
                          {item.image && item.image.trim() !== "" ? (
                            <img
                              src={item.image}
                              alt={item.name}
                              className="h-full w-full object-cover"
                            />
                          ) : (
                            <div className="flex flex-col items-center justify-center h-full text-slate-400 opacity-60">
                              <ImageIcon
                                size={32}
                                strokeWidth={1.5}
                                className="mb-1"
                              />
                              <span className="text-xs">No image provided</span>
                            </div>
                          )}
                        </div>
                        <div className="flex flex-col flex-1 p-2.5 justify-between">
                          <div>
                            <h3 className="text-sm font-semibold text-slate-800 line-clamp-2 break-words mb-2 min-h-[2.5rem]">
                              {item.name}
                            </h3>
                            <p className="text-xs text-slate-500 font-medium mb-1 flex items-center gap-1">
                              <UserGroupIcon size={12} className="inline" />
                              Capacity:{" "}
                              <span className="font-medium text-slate-700">
                                {isValidCap
                                  ? formatCapacity(rawCap)
                                  : "Not specified"}
                              </span>
                            </p>
                            <p className="text-xs text-slate-600 line-clamp-2 leading-tight mb-3 min-h-[2rem]">
                              {item.description || "No description available"}
                            </p>
                          </div>
                          <button
                            onClick={() => handleOpenBooking(item)}
                            disabled={
                              item.is_maintenance ||
                              item.status === "maintenance"
                            }
                            className={`w-full mt-auto py-2 px-3 text-xs font-semibold rounded-lg border transition-colors duration-150 ${
                              item.is_maintenance ||
                              item.status === "maintenance"
                                ? "border-slate-200 text-slate-400 bg-slate-50 cursor-not-allowed"
                                : "border-blue-600 text-blue-700 hover:bg-blue-600 hover:text-white"
                            }`}>
                            {item.is_maintenance ||
                            item.status === "maintenance"
                              ? "Under Maintenance"
                              : bookingActionLabel}
                          </button>
                        </div>
                      </div>
                    );
                  })}
              </div>
            )}
          </div>
        )}

        {/* Vehicles Section (Shown if mainFilter is 'all', 'vehicle', or 'maintenance') */}
        {(mainFilter === "all" ||
          mainFilter === "vehicle" ||
          mainFilter === "maintenance") && (
          <div>
            <h2 className="text-sm font-semibold text-slate-700 flex items-center gap-2 mb-3">
              <Car size={18} className="text-blue-700" /> Vehicles Overview
            </h2>
            {loading ? (
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 w-full animate-pulse">
                {Array.from({ length: 4 }).map((_, i) => (
                  <div
                    key={i}
                    className="bg-white rounded-xl border border-slate-200/80 p-0 overflow-hidden shadow-2xs">
                    <div className="w-full h-28 sm:h-32 bg-slate-200/70 relative">
                      <div className="w-14 h-4 rounded-full bg-slate-300/60 absolute top-2 right-2"></div>
                    </div>
                    <div className="p-3 sm:p-4 flex flex-col gap-2.5">
                      <div className="h-4 w-3/4 bg-slate-200 rounded-md"></div>
                      <div className="h-3 w-1/3 bg-slate-200/80 rounded-md"></div>
                      <div className="h-3 w-full bg-slate-200/60 rounded-md"></div>
                      <div className="h-3 w-4/5 bg-slate-200/60 rounded-md"></div>
                      <div className="h-8 w-full bg-slate-200 rounded-lg mt-3"></div>
                    </div>
                  </div>
                ))}
              </div>
            ) : filteredVehicles.filter(
                (v) =>
                  mainFilter !== "maintenance" ||
                  v.is_maintenance ||
                  v.status === "maintenance",
              ).length === 0 ? (
              <div className="rounded-lg border border-dashed border-slate-200/80 bg-white p-4 text-center text-[12px] text-slate-500">
                {searchQuery
                  ? "No vehicles match your current search. Try adjusting your search."
                  : "No vehicles found in this category."}
              </div>
            ) : (
              <div className="grid grid-cols-2 gap-4 w-full max-w-full sm:grid-cols-2 lg:grid-cols-4">
                {filteredVehicles
                  .filter(
                    (v) =>
                      mainFilter !== "maintenance" ||
                      v.is_maintenance ||
                      v.status === "maintenance",
                  )
                  .map((item) => {
                    const isMaintenance =
                      item.is_maintenance || item.status === "maintenance";
                    const unitDetails =
                      item.unit_name || item.unit_details || item.capacity;
                    const rawUnit = (unitDetails || "").trim();
                    const isValidUnit =
                      rawUnit && rawUnit !== "-" && rawUnit !== "N/A";

                    return (
                      <div
                        key={item.resource_id || item.id}
                        onClick={() =>
                          !isMaintenance && handleOpenBooking(item)
                        }
                        className={`flex flex-col h-full rounded-xl bg-white border border-slate-200/80 overflow-hidden transition transform hover:shadow-md hover:-translate-y-0.5 ${isMaintenance ? "opacity-60 cursor-not-allowed" : ""}`}>
                        <div className="relative w-full h-24 sm:h-32 bg-gradient-to-br from-slate-100 to-slate-200 flex items-center justify-center shrink-0 overflow-hidden rounded-t-lg relative">
                          <span
                            className={`absolute top-2 right-2 z-10 px-2.5 py-0.5 text-[11px] font-medium rounded-full ${
                              item.available
                                ? "bg-blue-50 text-blue-700 border border-blue-200/60"
                                : item.is_maintenance ||
                                    item.status === "maintenance"
                                  ? "bg-yellow-50 text-yellow-800 border border-yellow-200/60"
                                  : "bg-slate-100 text-slate-600 border border-slate-300/60"
                            }`}>
                            {item.available
                              ? "Available"
                              : item.is_maintenance ||
                                  item.status === "maintenance"
                                ? "Maintenance"
                                : "Unavailable"}
                          </span>
                          <span className="absolute top-2 left-2 z-10 rounded-full border border-blue-100 bg-white/95 px-2 py-1 text-[10px] font-semibold text-blue-800 shadow-sm">
                            {formatResourcePrice(item.price_per_hour)} / hour
                          </span>
                          {item.image && item.image.trim() !== "" ? (
                            <img
                              src={item.image}
                              alt={item.name}
                              className="h-full w-full object-cover"
                            />
                          ) : (
                            <div className="flex flex-col items-center justify-center h-full text-slate-400 opacity-60">
                              <ImageIcon
                                size={32}
                                strokeWidth={1.5}
                                className="mb-1"
                              />
                              <span className="text-xs">No image provided</span>
                            </div>
                          )}
                        </div>
                        <div className="flex flex-col flex-1 p-2.5 justify-between">
                          <div>
                            <h3 className="text-sm font-semibold text-slate-800 line-clamp-2 break-words mb-2 min-h-[2.5rem]">
                              {item.name}
                            </h3>
                            <p className="text-xs text-slate-500 font-medium mb-1 flex items-center gap-1">
                              <UserGroupIcon size={12} className="inline" />
                              Unit Details:{" "}
                              <span className="font-medium text-slate-700">
                                {isValidUnit ? rawUnit : "Not specified"}
                              </span>
                            </p>
                            <p className="text-xs text-slate-600 line-clamp-2 leading-tight mb-3 min-h-[2rem]">
                              {item.description || "No description available"}
                            </p>
                          </div>
                          <button
                            onClick={() => handleOpenBooking(item)}
                            disabled={
                              item.is_maintenance ||
                              item.status === "maintenance"
                            }
                            className={`w-full mt-auto py-2 px-3 text-xs font-semibold rounded-lg border transition-colors duration-150 ${
                              item.is_maintenance ||
                              item.status === "maintenance"
                                ? "border-slate-200 text-slate-400 bg-slate-50 cursor-not-allowed"
                                : "border-blue-600 text-blue-700 hover:bg-blue-600 hover:text-white"
                            }`}>
                            {item.is_maintenance ||
                            item.status === "maintenance"
                              ? "Under Maintenance"
                              : bookingActionLabel}
                          </button>
                        </div>
                      </div>
                    );
                  })}
              </div>
            )}
          </div>
        )}
      </div>

      <FacilityBookingModal
        isOpen={!!selectedResource && resourceType === "facility"}
        onClose={handleCloseFacilityBooking}
        onSubmit={handleBookingSubmit}
        onOverrideApplied={setSpecialEventOverrideResult}
        selectedFacility={selectedResource}
        availableFacilities={resources.filter(
          (resource) => resource.type?.toLowerCase() === "facility",
        )}
        availableVehicles={resources.filter(
          (resource) => resource.type?.toLowerCase() === "vehicle",
        )}
        onAddVehicle={handleAddVehicleToFacility}
        onSelectFacility={setSelectedResource}
        isDirectUse={isSuperAdmin}
      />

      <VehicleBookingModal
        isOpen={
          !!selectedResource &&
          (resourceType === "vehicle" ||
            (resourceType === "facility" && !!facilityVehicle))
        }
        onClose={handleCloseVehicleBooking}
        onSubmit={handleBookingSubmit}
        onOverrideApplied={setSpecialEventOverrideResult}
        selectedVehicle={facilityVehicle || selectedResource}
        onSelectVehicle={handleSelectVehicle}
        availableVehicles={resources.filter(
          (resource) => resource.type?.toLowerCase() === "vehicle",
        )}
        initialValues={facilityVehicle ? facilityVehiclePrefill : null}
        isDirectUse={isSuperAdmin}
      />
      <SpecialEventOverrideResult
        result={specialEventOverrideResult}
        onDismiss={() => setSpecialEventOverrideResult(null)}
      />
    </div>
  );
}
