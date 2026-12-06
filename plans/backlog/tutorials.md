# LaraKube Video Tutorial Strategy & Roadmap

This document outlines the strategy for producing high-impact video content for LaraKube, targeting Laravel developers and companies transitioning to Kubernetes.

## 🎯 Target Audience
1.  **The "Forge" Developer:** Comfortable with PHP but intimidated by Kubernetes YAML.
2.  **The Agency Owner:** Looking for a standardized, scalable infrastructure for multiple client projects.
3.  **The Enterprise Architect:** Needs a reliable, repeatable way to deploy Laravel at scale with high-performance standards (Octane/FrankenPHP).

---

## 🎥 Series 1: "LaraKube Fundamentals" (Zero to Hero)

### Episode 1: The 5-Minute Cluster
*   **Hook:** "Stop managing Docker Compose. Start orchestrating."
*   **Narrative:** Walk through the initial friction of setting up a local K8s environment and how LaraKube solves it in one command.
*   **Key Moments:**
    *   `larakube new`: The interactive wizard experience.
    *   Choosing the "FrankenPHP Masterpiece" (The default high-performance choice).
    *   `larakube up`: Watching the automated resource creation.
    *   `larakube trust`: The "Magic" moment where SSL just works on `.dev.test`.
*   **Tech Tip:** Highlight that **zero host dependencies** means no more "Version Mismatch" errors across the team.

### Episode 2: The Control Plane (Dashboard & Operations)
*   **Hook:** "Kubernetes is no longer a black box."
*   **Narrative:** Transition from the CLI to the System Dashboard. Show that LaraKube isn't just for deployment; it's for long-term management.
*   **Key Moments:**
    *   Launching the Dashboard via `larakube dashboard`.
    *   **Live Logs:** Streaming logs from multiple pods into one terminal UI.
    *   **Self-Healing Demo:** Kill a pod via the dashboard/CLI and watch Kubernetes instantly resurrect it.
    *   **Resource Monitoring:** Checking CPU/RAM pressure on the cluster.

### Episode 3: Advanced Architectures (The Full Stack)
*   **Hook:** "Scale your Laravel app to the moon."
*   **Narrative:** Moving beyond a simple web app. How to handle Redis, Meilisearch, Reverb (WebSockets), and Horizon (Workers).
*   **Key Moments:**
    *   Using flags: `larakube new --frankenphp --reverb --horizon --meilisearch`.
    *   Explaining **Hard Dependencies**: Why Reverb triggers a LoadBalancer and how LaraKube handles the networking.
    *   **K3D Bridge:** Showing how local dev perfectly mirrors production.

---

## 🏢 The "Business Case" for Companies
*Use these points for a "Why LaraKube?" segment or a dedicated video for CTOs.*

1.  **Cost Efficiency:** Replace expensive managed PaaS with raw cloud compute, using LaraKube to handle the complexity.
2.  **DevOps Independence:** Empower Laravel developers to manage their own infrastructure without a dedicated DevOps team.
3.  **Standardization:** Every project in the company follows the same "Blueprint," making it easy for developers to switch between projects.
4.  **Future-Proofing:** LaraKube generates standard Kubernetes manifests. There is **zero lock-in**. You can take your manifests to any K8s cluster (EKS, GKE, DigitalOcean) and they will work.

---

## 🎨 Visual Assets & Branding Tips
*   **Color Palette:** Use the LaraKube Indigo and Teal (consistent with the Dashboard UI).
*   **Font:** Use a high-contrast monospace font for CLI demos (e.g., JetBrains Mono).
*   **Terminal Setup:** Use a clean terminal theme with `larakube` specific aliases or prompts to make the command output pop.
*   **The "LaraKube Logo":** Use the SVG logo found in `dashboard/public/logo.svg` for watermarks and intros.

---

## 🛠 Technical Prerequisites for the Tutorial
To follow along with these videos, the user should have:
1.  **Docker Desktop** (or Colima/OrbStack).
2.  **kubectl** (LaraKube can help install this).
3.  **The LaraKube Binary** (Show the installation via `curl` or `brew`).

---

## 🚀 Future Content Ideas
*   **"The Migration Guide":** Moving from Laravel Forge to LaraKube.
*   **"FrankenPHP vs. Nginx":** A performance benchmark video.
*   **"CI/CD Mastery":** Automating LaraKube deployments with GitHub Actions.
