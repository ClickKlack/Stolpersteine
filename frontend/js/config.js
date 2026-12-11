// API-Basis-URL – für lokale Entwicklung ggf. anpassen
// Produktion (Deployment unter /verwaltung/ + /api/):  apiBase: '/api'
// Entwicklung (Backend als separater Prozess):         apiBase: 'http://localhost:8080/api'
const CONFIG = {
    apiBase: 'http://localhost:8080/api',
    // Öffentliche Website (für Links und QR-Codes). Produktion: '' (gleicher Host, Wurzel)
    websiteBase: 'http://localhost:8002',
};
