

#include <WiFi.h>
#include <HTTPClient.h>
#include <WebServer.h>
#include <Preferences.h>
#include <BLEDevice.h>
#include <BLEUtils.h>
#include <BLEScan.h>
#include <BLEAdvertisedDevice.h>


const char* WIFI_SSID      = "ISI_SSID";
const char* WIFI_PASSWORD  = "ISI_PASSWORD";

const char* BLE_SERVER_URL = "http://192.168.33.111/SimISFAL/api/ble_status.php";


const int RELAY_PIN  = 23;  
const int SENSOR_PIN = 21;  
const int RELAY_AKTIF    = LOW;   
const int RELAY_NONAKTIF = HIGH;  
const unsigned long DURASI_BUKA_MS = 5000; 

#define JUMLAH_SLOT 2

const int   SLOT_KOMPONEN_ID[JUMLAH_SLOT] = {23, 24};
const char* SLOT_NAMA[JUMLAH_SLOT]        = {"PLC Omron 1", "Laptop Lenovo 1"};

const int SLOT_RSSI_MIN[JUMLAH_SLOT] = {-85, -90};   
const int SLOT_RSSI_MAX[JUMLAH_SLOT] = {-30, -30};

inline bool dalamRentang(int slot, int rssi) {
  return rssi >= SLOT_RSSI_MIN[slot] && rssi <= SLOT_RSSI_MAX[slot];
}


#define HANDOVER_RSSI_TOL      20    
#define HANDOVER_MARGIN_DB     8     
#define ENROLL_RSSI_THRESHOLD  -55   
#define ENROLL_MARGIN_DB       8     
#define SCAN_DURATION_SEC      5
#define SCAN_INTERVAL_MS       10000
#define GRACE_PERIOD_MS        25000 
#define HEARTBEAT_MS           60000
#define MAX_SEEN               16

#define PIN_TOMBOL_DAFTAR      0     
#define PIN_LED                2     
#define JEDA_KLIK_MS           1200  

#define NVS_NAMESPACE          "simisfal"

BLEScan* pBLEScan;
Preferences prefs;

WebServer server(80);
bool pintuSedangTerbuka = false;
unsigned long waktuBukaMulai = 0;
unsigned long waktuCekWiFi = 0;

struct Slot {
  String mac;                
  bool   adaDiScan;
  int    rssiScan;
  int    lastRssi;            
  bool   pernahTerlihat;
  unsigned long terakhirTerlihat;
  String statusDikirim;
  unsigned long terakhirKirim;
};
Slot slots[JUMLAH_SLOT];

String seenMac[MAX_SEEN];
int    seenRssi[MAX_SEEN];
int    seenCount = 0;

int enrollSlot = -1;         
unsigned long waktuScanTerakhir = 0;


volatile int klikTertunda = 0;
volatile unsigned long klikTerakhirISR = 0;
void IRAM_ATTR isrTombol() {
  unsigned long now = millis();
  if (now - klikTerakhirISR > 150) {   
    klikTertunda++;
    klikTerakhirISR = now;
  }
}

void kedip(int kali, int ms) {
  for (int i = 0; i < kali; i++) {
    digitalWrite(PIN_LED, HIGH); delay(ms);
    digitalWrite(PIN_LED, LOW);  delay(ms);
  }
}

void resetSlot(int s) {
  slots[s].mac = "";
  slots[s].adaDiScan = false;
  slots[s].rssiScan = -127;
  slots[s].lastRssi = -127;
  slots[s].pernahTerlihat = false;
  slots[s].terakhirTerlihat = 0;
  slots[s].statusDikirim = "";
  slots[s].terakhirKirim = 0;
}

int cariSeen(const String& mac) {
  for (int i = 0; i < seenCount; i++) {
    if (seenMac[i] == mac) return i;
  }
  return -1;
}


void simpanSlot(int s) {
  String kMac  = "mac"  + String(s);
  String kRssi = "rssi" + String(s);
  prefs.begin(NVS_NAMESPACE, false);
  prefs.putString(kMac.c_str(), slots[s].mac);
  prefs.putInt(kRssi.c_str(), slots[s].lastRssi);
  prefs.end();
}

void muatSemuaSlot() {
  prefs.begin(NVS_NAMESPACE, false);
  for (int s = 0; s < JUMLAH_SLOT; s++) {
    String kMac  = "mac"  + String(s);
    String kRssi = "rssi" + String(s);
    String mac = prefs.getString(kMac.c_str(), "");
    if (mac.length() == 17) {
      slots[s].mac = mac;
      slots[s].lastRssi = prefs.getInt(kRssi.c_str(), -70);
      Serial.printf("[NVS] %s dipulihkan: MAC %s (RSSI terakhir %d)\n",
                    SLOT_NAMA[s], mac.c_str(), slots[s].lastRssi);
    }
  }
  prefs.end();
}

void hapusSemuaTersimpan() {
  prefs.begin(NVS_NAMESPACE, false);
  prefs.clear();
  prefs.end();
}

void mulaiPendaftaran(int slot) {
  enrollSlot = slot;
  Serial.printf("[DAFTAR] %s: pastikan HANYA tag itu yang dekat. Scan dijalankan sekarang...\n", SLOT_NAMA[slot]);
  waktuScanTerakhir = millis() - SCAN_INTERVAL_MS; 
}

void cekTombol() {
  if (klikTertunda > 0 && digitalRead(PIN_TOMBOL_DAFTAR) == HIGH && millis() - klikTerakhirISR > JEDA_KLIK_MS) {
    
    int n = klikTertunda;
    klikTertunda = 0;

    if (n >= 1 && n <= JUMLAH_SLOT) {
      Serial.printf("[TOMBOL] %d klik -> daftarkan %s\n", n, SLOT_NAMA[n - 1]);
      mulaiPendaftaran(n - 1);
    } else {
      Serial.printf("[TOMBOL] %d klik tidak dikenal (pakai 1 sampai %d klik).\n", n, JUMLAH_SLOT);
      kedip(6, 80);
    }
  }
}

bool parseFHN(uint8_t* payload, size_t len, uint8_t &frameType, uint8_t* eid4) {
  size_t i = 0;
  while (i < len) {
    uint8_t adLen = payload[i];
    if (adLen == 0 || i + adLen >= len) break;

    uint8_t adType = payload[i + 1];
    // 0x18 = tipe(1) + UUID(2) + frame(1) + EID(20)
    if (adType == 0x16 && adLen >= 0x18) {
      if (payload[i + 2] == 0xAA && payload[i + 3] == 0xFE) {
        uint8_t ft = payload[i + 4];
        if (ft == 0x40 || ft == 0x41) {
          frameType = ft;
          for (int k = 0; k < 4; k++) eid4[k] = payload[i + 5 + k];
          return true;
        }
      }
    }
    i += adLen + 1;
  }
  return false;
}


class MyAdvertisedDeviceCallbacks : public BLEAdvertisedDeviceCallbacks {
  void onResult(BLEAdvertisedDevice advertisedDevice) override {
    uint8_t frameType = 0;
    uint8_t eid4[4] = {0, 0, 0, 0};

    if (!parseFHN(advertisedDevice.getPayload(), advertisedDevice.getPayloadLength(), frameType, eid4)) {
      return; // bukan frame Find Hub
    }

    String mac = advertisedDevice.getAddress().toString().c_str();
    mac.toLowerCase();
    int rssi = advertisedDevice.getRSSI();

    Serial.printf("[FHN] frame 0x%02X | MAC %s | RSSI %d | EID %02X%02X%02X%02X...\n",
                  frameType, mac.c_str(), rssi, eid4[0], eid4[1], eid4[2], eid4[3]);

    int idx = cariSeen(mac);
    if (idx >= 0) {
      if (rssi > seenRssi[idx]) seenRssi[idx] = rssi;
    } else if (seenCount < MAX_SEEN) {
      seenMac[seenCount]  = mac;
      seenRssi[seenCount] = rssi;
      seenCount++;
    }
  }
};


void pastikanWiFi() {
  if (WiFi.status() == WL_CONNECTED) return;

  Serial.print("[WiFi] Menyambung ulang");
  WiFi.disconnect();
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  unsigned long mulai = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - mulai < 10000) {
    delay(300);
    Serial.print(".");
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("[WiFi] Terhubung, IP ESP32: ");
    Serial.println(WiFi.localIP());
  } else {
    Serial.println("[WiFi] Gagal tersambung.");
  }
}


void kirimStatus(int s, const String& status) {
  pastikanWiFi();
  if (WiFi.status() != WL_CONNECTED) {
    Serial.println("[HTTP] Dibatalkan: WiFi tidak tersambung.");
    return;
  }

  HTTPClient http;
  http.setConnectTimeout(5000);
  http.setTimeout(5000);
  http.begin(BLE_SERVER_URL);
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");

  String body = "status_ble=" + status + "&id_komponen=" + String(SLOT_KOMPONEN_ID[s]);
  int kode = http.POST(body);

  if (kode > 0) {
    Serial.printf("[HTTP] %s (id %d) '%s' terkirim | Response: %d\n",
                  SLOT_NAMA[s], SLOT_KOMPONEN_ID[s], status.c_str(), kode);
    slots[s].statusDikirim = status;
    slots[s].terakhirKirim = millis();
  } else {
    Serial.printf("[HTTP] GAGAL kirim %s '%s' | Kode: %d (%s)\n",
                  SLOT_NAMA[s], status.c_str(), kode, http.errorToString(kode).c_str());
    // statusDikirim tidak diubah -> dicoba lagi di siklus berikutnya
  }
  http.end();
}


void evaluasiScan() {
  unsigned long sekarang = millis();
  bool seenUsed[MAX_SEEN];
  for (int i = 0; i < MAX_SEEN; i++) seenUsed[i] = false;

  // 1. Tandai slot yang MAC-nya terlihat. Slot yang sedang didaftarkan dilewati:
  //    MAC lamanya boleh terpilih lagi, dan kalau pendaftaran gagal slot lama tetap utuh.
  for (int s = 0; s < JUMLAH_SLOT; s++) {
    slots[s].adaDiScan = false;
    if (s == enrollSlot) continue;
    if (slots[s].mac.length() == 0) continue;
    int idx = cariSeen(slots[s].mac);
    if (idx >= 0) {
      slots[s].adaDiScan = true;
      slots[s].rssiScan  = seenRssi[idx];
      seenUsed[idx] = true;
    }
  }

  /
  if (enrollSlot >= 0) {
    Slot &sl = slots[enrollSlot];
    int best = -1, second = -1;
    for (int c = 0; c < seenCount; c++) {
      if (seenUsed[c]) continue;
      if (best < 0 || seenRssi[c] > seenRssi[best]) { second = best; best = c; }
      else if (second < 0 || seenRssi[c] > seenRssi[second]) { second = c; }
    }

    bool berhasil = false;
    if (best < 0) {
      Serial.printf("[ENROLL] GAGAL %s: tidak ada frame Find Hub baru tertangkap.\n", SLOT_NAMA[enrollSlot]);
    } else if (seenRssi[best] < ENROLL_RSSI_THRESHOLD) {
      Serial.printf("[ENROLL] GAGAL %s: tag terdekat hanya %d dBm (perlu >= %d). Dekatkan lagi.\n",
                    SLOT_NAMA[enrollSlot], seenRssi[best], ENROLL_RSSI_THRESHOLD);
    } else if (second >= 0 && (seenRssi[best] - seenRssi[second]) < ENROLL_MARGIN_DB) {
      Serial.printf("[ENROLL] GAGAL %s: ambigu (%d dBm vs %d dBm). Jauhkan tag lainnya.\n",
                    SLOT_NAMA[enrollSlot], seenRssi[best], seenRssi[second]);
    } else {
      sl.mac = seenMac[best];
      sl.adaDiScan = true;
      sl.rssiScan = seenRssi[best];
      sl.lastRssi = seenRssi[best];
      sl.pernahTerlihat = false;     
      sl.statusDikirim = "";        
      seenUsed[best] = true;
      simpanSlot(enrollSlot);
      berhasil = true;
      Serial.printf("[ENROLL] OK %s -> MAC %s (RSSI %d dBm), tersimpan di flash\n",
                    SLOT_NAMA[enrollSlot], sl.mac.c_str(), sl.rssiScan);
    }

    if (berhasil) {
      kedip(2, 250);
    } else {
      kedip(6, 80);
      
      if (sl.mac.length() > 0) {
        int idx = cariSeen(sl.mac);
        if (idx >= 0 && !seenUsed[idx]) {
          sl.adaDiScan = true;
          sl.rssiScan  = seenRssi[idx];
          seenUsed[idx] = true;
        }
      }
    }
    enrollSlot = -1;
  }

  
  while (true) {
   
    int bs = -1, bc = -1, bd = 1000;
    for (int s = 0; s < JUMLAH_SLOT; s++) {
      if (slots[s].mac.length() == 0 || slots[s].adaDiScan) continue;
      for (int c = 0; c < seenCount; c++) {
        if (seenUsed[c] || !dalamRentang(s, seenRssi[c])) continue;
        int d = abs(slots[s].lastRssi - seenRssi[c]);
        if (d <= HANDOVER_RSSI_TOL && d < bd) { bd = d; bs = s; bc = c; }
      }
    }
    if (bs < 0) break;

    
    int pesaingD = 1000;
    for (int s = 0; s < JUMLAH_SLOT; s++) {
      if (slots[s].mac.length() == 0 || slots[s].adaDiScan) continue;
      for (int c = 0; c < seenCount; c++) {
        if (seenUsed[c] || !dalamRentang(s, seenRssi[c])) continue;
        if (s == bs && c == bc) continue;
        if (s != bs && c != bc) continue;
        int d = abs(slots[s].lastRssi - seenRssi[c]);
        if (d <= HANDOVER_RSSI_TOL && d < pesaingD) pesaingD = d;
      }
    }

    if (pesaingD - bd < HANDOVER_MARGIN_DB) {
      Serial.printf("[HANDOVER] Ambigu: %s punya pesaing dengan RSSI terlalu mirip. Tidak dipasangkan; daftarkan ulang bila perlu.\n",
                    SLOT_NAMA[bs]);
      break;
    }

    Serial.printf("[HANDOVER] %s: %s -> %s (RSSI %d dBm, selisih %d dB)\n",
                  SLOT_NAMA[bs], slots[bs].mac.c_str(), seenMac[bc].c_str(), seenRssi[bc], bd);
    slots[bs].mac = seenMac[bc];
    slots[bs].adaDiScan = true;
    slots[bs].rssiScan = seenRssi[bc];
    slots[bs].lastRssi = seenRssi[bc];
    seenUsed[bc] = true;
    simpanSlot(bs);
  }

 
  for (int s = 0; s < JUMLAH_SLOT; s++) {
    if (slots[s].mac.length() == 0) {
      Serial.printf("[SLOT] %s (id %d): belum didaftarkan\n", SLOT_NAMA[s], SLOT_KOMPONEN_ID[s]);
      continue;
    }

    bool detected = slots[s].adaDiScan && dalamRentang(s, slots[s].rssiScan);
    if (slots[s].adaDiScan) slots[s].lastRssi = slots[s].rssiScan;
    if (detected) {
      slots[s].terakhirTerlihat = sekarang;
      slots[s].pernahTerlihat = true;
    }

    bool dalamGrace = slots[s].pernahTerlihat && (sekarang - slots[s].terakhirTerlihat <= GRACE_PERIOD_MS);
    String status = (detected || dalamGrace) ? "terdeteksi" : "tidak_terdeteksi";

    String info;
    if (slots[s].adaDiScan) {
      info = "RSSI " + String(slots[s].rssiScan) + " (rentang " + String(SLOT_RSSI_MIN[s]) + " s/d " + String(SLOT_RSSI_MAX[s]) + ")";
      if (!dalamRentang(s, slots[s].rssiScan)) info += " DI LUAR RENTANG";
    }
    else if (!slots[s].pernahTerlihat) info = "belum terlihat sejak menyala (kalau ESP lama mati, daftarkan ulang)";
    else info = "tidak terlihat";

    Serial.printf("[SLOT] %s (id %d) MAC %s | %s -> %s\n",
                  SLOT_NAMA[s], SLOT_KOMPONEN_ID[s], slots[s].mac.c_str(), info.c_str(), status.c_str());

    bool berubah   = (status != slots[s].statusDikirim);
    bool heartbeat = (sekarang - slots[s].terakhirKirim >= HEARTBEAT_MS);
    if (berubah || heartbeat) {
      kirimStatus(s, status);
    }
  }
}


void jalankanScanBLE() {
  seenCount = 0;

  Serial.println("\n[BLE] --- Mulai scan ---");
  pBLEScan->start(SCAN_DURATION_SEC, false);
  pBLEScan->clearResults();
  Serial.printf("[BLE] MAC Find Hub unik tertangkap: %d\n", seenCount);

  evaluasiScan();
}


void cekPerintahSerial() {
  while (Serial.available()) {
    char c = Serial.read();
    if (c >= '1' && c < '1' + JUMLAH_SLOT) {
      mulaiPendaftaran(c - '1');
    } else if (c == '0') {
      for (int s = 0; s < JUMLAH_SLOT; s++) resetSlot(s);
      hapusSemuaTersimpan();
      Serial.println("[CMD] Semua slot dikosongkan (termasuk di flash).");
    } else if (c == 's') {
      for (int s = 0; s < JUMLAH_SLOT; s++) {
        Serial.printf("[STATUS] %s (id %d): MAC=%s | RSSI terakhir=%d | terkirim=%s\n",
                      SLOT_NAMA[s], SLOT_KOMPONEN_ID[s],
                      slots[s].mac.length() ? slots[s].mac.c_str() : "(kosong)",
                      slots[s].lastRssi, slots[s].statusDikirim.c_str());
      }
    }
  }
}


#define TAHAN_RESET_MS 3000

void cekTahanReset() {
  
  if (klikTertunda > 0 &&
      digitalRead(PIN_TOMBOL_DAFTAR) == LOW &&
      millis() - klikTerakhirISR >= TAHAN_RESET_MS) {
    for (int s = 0; s < JUMLAH_SLOT; s++) resetSlot(s);
    enrollSlot = -1;
    hapusSemuaTersimpan();
    Serial.println("[TOMBOL] Tahan 3 detik -> semua slot dikosongkan (termasuk di flash). Daftarkan ulang tag.");
    kedip(3, 150);
    while (digitalRead(PIN_TOMBOL_DAFTAR) == LOW) vTaskDelay(10 / portTICK_PERIOD_MS); 
    vTaskDelay(300 / portTICK_PERIOD_MS);  
    klikTertunda = 0;                      
  }
}


void kirimJSON(String json) {
  server.sendHeader("Access-Control-Allow-Origin", "*");
  server.sendHeader("Access-Control-Allow-Methods", "GET, POST, OPTIONS");
  server.sendHeader("Access-Control-Allow-Headers", "*");
  server.send(200, "application/json", json);
}

String bacaSensor() {
  
  return digitalRead(SENSOR_PIN) == LOW ? "closed" : "open";
}

void kunciPintu() {
  digitalWrite(RELAY_PIN, RELAY_AKTIF);      
  pintuSedangTerbuka = false;
}

void bukaPintu() {
  digitalWrite(RELAY_PIN, RELAY_NONAKTIF);   
  pintuSedangTerbuka = true;
  waktuBukaMulai = millis();
}

void handleBuka() {
  bukaPintu();
  kirimJSON("{\"sukses\":true,\"status\":\"ok\"}");
}

void handleKunci() {
  kunciPintu();
  kirimJSON("{\"sukses\":true,\"status\":\"ok\"}");
}

void handleStatus() {
  String pintu  = pintuSedangTerbuka ? "open" : "closed";
  String sensor = bacaSensor();
  String json = "{\"pintu\":\"" + pintu + "\",\"sensor\":\"" + sensor + "\"}";
  kirimJSON(json);
}

void handleSensor() {
  String json = "{\"sensor\":\"" + bacaSensor() + "\"}";
  kirimJSON(json);
}

void handleOptions() {
 
  server.sendHeader("Access-Control-Allow-Origin", "*");
  server.sendHeader("Access-Control-Allow-Methods", "GET, POST, OPTIONS");
  server.sendHeader("Access-Control-Allow-Headers", "*");
  server.send(204);
}

void taskBLE(void* param) {
  for (;;) {
    cekPerintahSerial();
    cekTahanReset();
    cekTombol();

    if (millis() - waktuScanTerakhir >= SCAN_INTERVAL_MS) {
      waktuScanTerakhir = millis();
      jalankanScanBLE();
    }
    vTaskDelay(50 / portTICK_PERIOD_MS);
  }
}


void setup() {
  Serial.begin(115200);
  delay(500);
  Serial.println("\n=== SiMISFAL - Pintu EM Lock + BLE Scanner 2 Tag Find Hub ===");

  
  pinMode(RELAY_PIN, OUTPUT);
  pinMode(SENSOR_PIN, INPUT_PULLUP);
  kunciPintu();


  for (int s = 0; s < JUMLAH_SLOT; s++) resetSlot(s);
  muatSemuaSlot();
  pinMode(PIN_LED, OUTPUT);
  digitalWrite(PIN_LED, LOW);
  pinMode(PIN_TOMBOL_DAFTAR, INPUT_PULLUP);
  attachInterrupt(digitalPinToInterrupt(PIN_TOMBOL_DAFTAR), isrTombol, FALLING);


  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  Serial.printf("[WiFi] Menyambung ke SSID \"%s\"", WIFI_SSID);
  unsigned long mulaiWiFi = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - mulaiWiFi < 15000) {
    delay(400);
    Serial.print(".");
  }
  if (WiFi.status() == WL_CONNECTED) {
    Serial.print("\n[WiFi] Terhubung, IP ESP32: ");
    Serial.println(WiFi.localIP());
    Serial.println("[PINTU] Isi kolom 'esp32_ip' pada tabel ruangan dengan: http://<IP di atas>");
  } else {
    Serial.println("\n[WiFi] GAGAL tersambung (timeout 15 detik). Akan dicoba lagi otomatis.");
  }


  server.on("/buka", HTTP_POST, handleBuka);
  server.on("/kunci", HTTP_POST, handleKunci);
  server.on("/status", HTTP_GET, handleStatus);
  server.on("/sensor", HTTP_GET, handleSensor);
  server.on("/buka", HTTP_OPTIONS, handleOptions);
  server.on("/kunci", HTTP_OPTIONS, handleOptions);
  server.begin();

  // 5. BLE
  BLEDevice::init("");
  pBLEScan = BLEDevice::getScan();
  pBLEScan->setAdvertisedDeviceCallbacks(new MyAdvertisedDeviceCallbacks());
  pBLEScan->setActiveScan(true);
  pBLEScan->setInterval(100);
  pBLEScan->setWindow(99);

  Serial.println("[INFO] Daftarkan tag: dekatkan satu tag, lalu tekan tombol BOOT (1 klik = Tag 1, 2 klik = Tag 2)");
  Serial.println("[INFO] Tahan BOOT 3 detik = kosongkan semua slot. Atau lewat Serial: 1 / 2 = daftar, 0 = kosongkan, s = status.");

  waktuScanTerakhir = millis() - SCAN_INTERVAL_MS; 
 
  xTaskCreatePinnedToCore(taskBLE, "taskBLE", 12288, NULL, 1, NULL, 0);
}

void loop() {
  server.handleClient();

  
  if (pintuSedangTerbuka && (millis() - waktuBukaMulai >= DURASI_BUKA_MS)) {
    kunciPintu();
  }

 
  if (WiFi.status() != WL_CONNECTED && millis() - waktuCekWiFi >= 15000) {
    waktuCekWiFi = millis();
    WiFi.reconnect();
  }

  delay(2);
}
