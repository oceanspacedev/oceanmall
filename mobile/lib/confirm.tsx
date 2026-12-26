import { Button } from '@/components/ui/button';
import { Text } from '@/components/ui/text';
import { cn } from '@/lib/utils';
import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Modal, Platform, Pressable, View, type AlertOptions } from 'react-native';

export type ConfirmButton = {
  text?: string;
  style?: 'default' | 'cancel' | 'destructive';
  /** The choice in use, in a list of choices. */
  selected?: boolean;
  onPress?: () => void;
};

type DialogRequest = {
  title: string;
  message?: string;
  buttons: ConfirmButton[];
  cancelable: boolean;
};

type Listener = (req: DialogRequest | null) => void;

const listeners = new Set<Listener>();

function emit(req: DialogRequest | null) {
  listeners.forEach((listener) => listener(req));
}

/**
 * Alert, confirmation or list of choices. iOS shows its own `Alert.alert`. Android and Expo Web get
 * the Modal below: Android's dialog writes its buttons in teal capitals and drops a fourth one, and
 * on web `Alert.alert` does nothing.
 */
export function confirmAlert(
  title: string,
  message?: string,
  buttons: ConfirmButton[] = [{ text: 'OK' }],
  options?: AlertOptions
): void {
  if (Platform.OS === 'ios') {
    Alert.alert(title, message, buttons, options);
    return;
  }

  const list = buttons.length > 0 ? buttons : [{ text: 'OK' }];
  emit({
    title,
    message,
    buttons: list,
    cancelable: options?.cancelable ?? true,
  });
}

export function ConfirmProvider({ children }: { children: ReactNode }) {
  const [request, setRequest] = useState<DialogRequest | null>(null);

  useEffect(() => {
    listeners.add(setRequest);
    return () => {
      listeners.delete(setRequest);
    };
  }, []);

  const close = () => setRequest(null);

  const handlePress = (btn: ConfirmButton) => {
    close();
    btn.onPress?.();
  };

  return (
    <>
      {children}
      <Modal
        visible={Boolean(request)}
        transparent
        statusBarTranslucent
        navigationBarTranslucent
        animationType="fade"
        onRequestClose={() => {
          if (request?.cancelable) {
            close();
          }
        }}>
        <View className="flex-1 items-center justify-center bg-black/50 p-4">
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="Tutup dialog"
            onPress={() => {
              if (request?.cancelable) {
                close();
              }
            }}
            className="absolute inset-0"
          />
          {request ? (
            <View className="w-full max-w-sm rounded-md bg-white p-5">
              <Text
                role="heading"
                aria-level={2}
                className="font-semibold text-base text-foreground">
                {request.title}
              </Text>
              {request.message ? (
                <Text className="mt-1.5 text-sm text-muted-foreground">{request.message}</Text>
              ) : null}
              <View
                className={cn(
                  'mt-4 gap-2',
                  request.buttons.length === 2 ? 'flex-row flex-wrap justify-end' : 'flex-col'
                )}>
                {request.buttons.map((button, index) => {
                  const isDestructive = button.style === 'destructive';
                  // One filled button: the action to confirm, or the choice in use.
                  const isPlain =
                    button.style === 'cancel' ||
                    (request.buttons.length > 2 && !isDestructive && !button.selected);
                  return (
                    <Button
                      key={`${button.text ?? 'btn'}-${index}`}
                      variant={isPlain ? 'outline' : isDestructive ? 'destructive' : 'default'}
                      size="sm"
                      accessibilityState={button.selected ? { selected: true } : undefined}
                      onPress={() => handlePress(button)}
                      className={cn(
                        'min-h-10 rounded-sm px-4',
                        request.buttons.length > 2 && 'w-full justify-center'
                      )}>
                      <Text
                        className={cn(
                          'font-medium text-sm',
                          isPlain ? 'text-foreground' : 'text-white'
                        )}>
                        {button.text ?? 'OK'}
                      </Text>
                    </Button>
                  );
                })}
              </View>
            </View>
          ) : null}
        </View>
      </Modal>
    </>
  );
}
