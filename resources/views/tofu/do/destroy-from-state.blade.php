{{-- The provider alone: enough for `tofu destroy` to remove everything recorded in remote state
     from a fresh container that never had the original main.tf. The do_token comes from
     TF_VAR_do_token at runtime (never written here). --}}
terraform {
  required_providers {
    digitalocean = {
      source  = "digitalocean/digitalocean"
      version = "~> 2.0"
    }
  }
}

variable "do_token" {
  type      = string
  sensitive = true
}

provider "digitalocean" {
  token = var.do_token
}
