      volumes:
        - name: source
          hostPath:
            path: {{ $config->getPath() }}
            type: Directory
        - name: node-modules
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-node-modules
        - name: dev-cache
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-dev-cache
