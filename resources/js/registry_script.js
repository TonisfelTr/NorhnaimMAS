import flatpickr from "flatpickr";
import "flatpickr/dist/flatpickr.min.css";
import TomSelect from "tom-select";
import "tom-select/dist/css/tom-select.bootstrap5.css";
import { Modal } from "bootstrap"; // Импортируем модуль для модальных окон

document.addEventListener("DOMContentLoaded", () => {
    const doctorField = document.getElementById("doctor-field");
    const patientField = document.getElementById("patient-field");
    const datetimeField = document.getElementById("for_datetime");
    const modal = document.getElementById("time-unavailable-modal");
    const form = datetimeField?.closest("form");
    if (!doctorField || !patientField || !datetimeField || !form || !modal) return;

    // Search existing options only; do not create doctor or patient IDs.
    for (const field of [doctorField, patientField]) {
        if (!field.tomselect) {
            new TomSelect(field, {
                create: false,
                sortField: {field: "text", direction: "asc"},
            });
        }
    }

    const getDoctorId = () => doctorField.value || null;

    // Инициализация flatpickr для выбора даты и времени
    const sessionPicker = flatpickr(datetimeField, {
        enableTime: true,
        dateFormat: "Y-m-d H:i",
        minuteIncrement: 30,
        time_24hr: true,
        minDate: "today",
        locale: {
            firstDayOfWeek: 1,
        },
        onClose: async (selectedDates, dateStr) => {
            const doctorId = getDoctorId();

            if (!doctorId || !dateStr) {
                console.warn("Доктор не выбран.");
                return;
            }

            // Проверка на занятость времени
            const isAvailable = await checkAvailability(doctorId, dateStr);

            if (!isAvailable) {
                showModal(); // Показываем модальное окно
                sessionPicker.clear(); // Сбрасываем выбранное значение
            }
        },
    });

    // Функция проверки доступности времени
    const checkAvailability = async (doctorId, datetime) => {
        try {
            const params = new URLSearchParams({doctor_id: doctorId, for_datetime: datetime});
            const response = await fetch(`/admin/dictionary/check-availability?${params}`);
            if (!response.ok) {
                throw new Error("Ошибка сети");
            }

            const data = await response.json();
            return data.available;
        } catch (error) {
            console.error("Ошибка проверки доступности времени:", error);
            return true; // В случае ошибки считаем доступным
        }
    };

    // Показываем модальное окно
    const showModal = () => {
        const modalInstance = new Modal(modal); // Используем модуль Bootstrap
        modalInstance.show();
    };

    // Обработчик отправки формы
    form.addEventListener("submit", (event) => {
        if (!datetimeField.value) {
            event.preventDefault();
            console.warn("Поле for_datetime не заполнено.");
        }
    });
});
