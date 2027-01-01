{{-- Google Cloud Platform VPS stack: Compute Engine VM + VPC Ingress Firewall.
     Rendered by cloud:create into ~/.larakube/tofu/<stack>/main.tf.
     Credentials are passed via environment variables (never written directly into HCL). --}}
@php
    // Firewall rules match by tag, so a shared tag would open one server's ports on every other.
    $firewallTag = 'larakube-'.substr(md5($dropletName), 0, 16);

    // Left unsaid, Google picks its slowest disk, too slow for Kubernetes and a database at this size.
    // Its newest families take Hyperdisk only.
    $diskType = in_array(explode('-', $size)[0], ['n4', 'c4', 'c4d'], true) ? 'hyperdisk-balanced' : 'pd-balanced';
@endphp
terraform {
  required_providers {
    google = {
      source  = "hashicorp/google"
      version = "~> 6.0"
    }
  }
}

variable "gcp_project_id" {
  type        = string
  description = "Google Cloud Project ID"
}

variable "gcp_credentials" {
  type        = string
  default     = null
  sensitive   = true
  description = "Optional service account JSON key content"
}

provider "google" {
  project     = var.gcp_project_id
  region      = "{{ $region }}"
  credentials = var.gcp_credentials
}

{{-- A resize leaves this out: reading it back needs the Cloud Resource Manager API, which many projects
     have switched off, and a server that exists already proves Compute Engine is on. --}}
@unless($sizeOnly ?? false)
# Automatically ensure the Compute Engine API is active (idempotent, won't disable on teardown).
resource "google_project_service" "compute" {
  service            = "compute.googleapis.com"
  disable_on_destroy = false
}
@endunless

# A reserved address, not an ephemeral one: changing the machine type stops the VM, and GCP may
# release an ephemeral IP on stop. The k3s API certificate, kubeconfig and DNS all name this IP.
resource "google_compute_address" "larakube" {
  name   = "{{ $dropletName }}-ip"
  region = "{{ $region }}"
@if($sizeOnly ?? false)

  lifecycle {
    ignore_changes = all
  }
@endif
@unless($sizeOnly ?? false)

  depends_on = [google_project_service.compute]
@endunless
}

resource "google_compute_instance" "larakube" {
  name         = "{{ $dropletName }}"
  machine_type = "{{ $size }}"
  zone         = "{{ $zone ?? ($region . '-a') }}"

  allow_stopping_for_update = true

  tags = ["larakube-vps", "{{ $firewallTag }}", "http-server", "https-server"]

  boot_disk {
    auto_delete = true
    initialize_params {
      image = "{{ $image ?? 'ubuntu-os-cloud/ubuntu-2404-lts-amd64' }}"
      size  = {{ $diskSize ?? 30 }}
      type  = "{{ $diskType }}"
    }
  }

  network_interface {
    network = "default"
    access_config {
      nat_ip = google_compute_address.larakube.address
    }
  }

  metadata = {
    # Disable OS Login to permit direct root SSH key authentication for K3s automation
    enable-oslogin = "FALSE"
@if(! empty($sshAuthorizedKeys))
    ssh-keys       = join("\n", [@foreach($sshAuthorizedKeys as $authorizedKey)"larakube:{{ $authorizedKey }}", @endforeach])
@else
    ssh-keys       = "root:{{ $sshPubKey }}"
@endif
@if(isset($sshPort) && (int) $sshPort !== 22)
    "startup-script" = <<-EOF
#!/bin/bash
@include('tofu.partials.ssh-port-script')
    EOF
@endif
  }

@if($sizeOnly ?? false)
  # Written again from the recorded state to change the machine type, and nothing else.
  lifecycle {
    ignore_changes = [boot_disk, network_interface, metadata, metadata_startup_script, tags, labels, scheduling, service_account, attached_disk, shielded_instance_config]
  }
@else
  # A disk can be grown or swapped after the server is made. Google can only set these when it makes
  # the server, so without this the next apply would delete the server and make a new one.
  lifecycle {
    ignore_changes = [boot_disk[0].initialize_params[0].size, boot_disk[0].initialize_params[0].type]
  }
@endif
@unless($sizeOnly ?? false)

  depends_on = [google_project_service.compute]
@endunless
}

resource "google_compute_firewall" "larakube_ingress" {
  name    = "{{ $dropletName }}-fw-ingress"
  network = "default"

  # SSH — restricted to admin CIDR when provided, else open.
  allow {
    protocol = "tcp"
    ports    = ["{{ $sshPort ?? 22 }}"]
  }

  # k3s API (6443) — restricted to admin CIDR when provided, else open.
  allow {
    protocol = "tcp"
    ports    = ["6443"]
  }

  source_ranges = [{!! trim(str_replace([', "::/0"', '"::/0",', '"::/0"', '[', ']'], '', $sshSources)) !!}]
  target_tags   = ["{{ $firewallTag }}"]
@unless($sizeOnly ?? false)

  depends_on = [google_project_service.compute]
@endunless
}

# HTTP / HTTPS (80, 443) — open for Traefik ingress + ACME HTTP-01 challenges.
resource "google_compute_firewall" "larakube_http" {
  name    = "{{ $dropletName }}-fw-http"
  network = "default"

  allow {
    protocol = "tcp"
    ports    = ["80", "443"]
  }

  source_ranges = ["0.0.0.0/0"]
  target_tags   = ["{{ $firewallTag }}"]
@unless($sizeOnly ?? false)

  depends_on = [google_project_service.compute]
@endunless
}

output "ip" {
  value = google_compute_address.larakube.address
}

output "id" {
  value = google_compute_instance.larakube.id
}
